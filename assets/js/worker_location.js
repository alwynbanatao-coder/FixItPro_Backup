/* Fixed booking identity, one visible-tab GPS leader, bounded-rate recovery. */
window.FixItWorkerLocation = (() => {
  const instances = new Map();
  const cancelled = () => Object.assign(new Error('Location attempt cancelled.'), {cancelled:true});
  const describeError = error => error?.code===1
    ? 'Location permission was denied. Open browser/site settings, allow Location for this site, then choose Retry location access.'
    : error?.code===2 ? 'GPS position is unavailable. Move to an open area or check device location services.'
    : error?.code===3 ? 'GPS timed out. Keep this page visible and retry outdoors.' : 'GPS is temporarily unavailable. Retry location access.';
  function start(options) {
    const config = Object.freeze({...options});
    const identity = `${config.bookingId}:${config.travelSessionMs}`;
    const existing = instances.get(config.workerId);
    if (existing) return existing.identity === identity ? existing.control : Object.freeze({stop(){},retry:()=>false,isStopped:()=>true});
    const doc = typeof document === 'undefined' ? null : document;
    const now = () => typeof performance === 'undefined' ? Date.now() : performance.now();
    const interval = Math.max(4000, Number(config.intervalMs) || 4000);
    const maxAge = config.maxAgeMs || 60000, maxAccuracy = config.maxAccuracy || 50;
    const key = 'fixitpro-gps-worker-' + config.workerId;
    const owner = crypto.randomUUID ? crypto.randomUUID() : String(Math.random()) + Date.now();
    let stopped = !config.enabled || !(config.bookingId > 0 && config.travelSessionMs > 0);
    let paused = false, permissionBlocked = false, timer = null, controller = null, watcher = null;
    let latestFix = null, fixWaiter = null, statusTimer = null, statusRequest = null, legacyPosition = false;
    let arrivalRefreshBusy = false, lockHeld = false;
    let releaseLock = null, generation = 0, inFlight = false, failures = 0, lastTimestamp = 0, lastUpload = -Infinity, lastUploadedFix = null;
    const visible = () => !doc?.hidden;
    const online = () => navigator.onLine !== false;
    const leaseValue = () => { try { return JSON.parse(localStorage.getItem(key) || 'null'); } catch { return null; } };
    function message(text, retry = false) {
      if (config.statusElement) config.statusElement.textContent = text;
      if (config.retryElement) { config.retryElement.hidden = !retry; config.retryElement.style.display = retry ? '' : 'none'; config.retryElement.disabled = stopped; }
    }
    function release() {
      releaseLock?.(); releaseLock = null;
      lockHeld = false;
      try { if (leaseValue()?.owner === owner) localStorage.removeItem(key); } catch {}
    }
    function invalidate() {
      generation++; clearTimeout(timer); clearTimeout(statusTimer); timer = null;
      if (watcher !== null) navigator.geolocation.clearWatch(watcher);
      watcher = null; latestFix = null; if (fixWaiter) { clearTimeout(fixWaiter.timeout); fixWaiter.reject(cancelled()); fixWaiter=null; }
      controller?.abort(); statusRequest?.abort(); release();
    }
    function stop(text = 'Location sharing stopped for this booking.') {
      stopped = true; invalidate(); message(text);
    }
    function pause(text, needsPermission = false) {
      paused = true; permissionBlocked = needsPermission; invalidate(); message(text, true);
    }
    function schedule(fn, ms) { clearTimeout(timer); if (!stopped && !paused) timer = setTimeout(fn, ms); }
    function lease() {
      try {
        const current = leaseValue();
        if (current && current.owner !== owner && current.until > Date.now()) return false;
        localStorage.setItem(key, JSON.stringify({owner,until:Date.now()+90000}));
        return leaseValue()?.owner === owner;
      } catch { pause('GPS coordination storage is unavailable. Enable site storage, then retry.'); return false; }
    }
    function position() {
      if (legacyPosition) return new Promise((resolve,reject) => {
        const timeout=setTimeout(()=>reject({code:3}),15000);
        navigator.geolocation.getCurrentPosition(fix=>{clearTimeout(timeout);resolve(fix);},error=>{clearTimeout(timeout);reject(error);},
          {enableHighAccuracy:true,maximumAge:0,timeout:15000});
      });
      if (latestFix) { const fix=latestFix; latestFix=null; return Promise.resolve(fix); }
      return new Promise((resolve,reject) => {
        const timeout=setTimeout(()=>{if(fixWaiter?.timeout===timeout){fixWaiter=null;reject({code:3});}},15000);
        fixWaiter={resolve,reject,timeout};
      });
    }
    function watch() {
      if (watcher !== null) return;
      if (!navigator.geolocation?.watchPosition) {
        if (navigator.geolocation?.getCurrentPosition) { legacyPosition=true;return; }
        pause('Continuous GPS is unavailable in this browser. Use a supported secure browser or manual arrival confirmation.',true); return;
      }
      try {
        watcher=navigator.geolocation.watchPosition(fix => {
          if (stopped || paused || !visible() || !online()) return;
          if (fix?.coords && Number.isFinite(fix.coords.latitude) && Number.isFinite(fix.coords.longitude)) {
            config.onFix?.({
              lat: fix.coords.latitude,
              lng: fix.coords.longitude,
              accuracy: fix.coords.accuracy,
              timestamp: Math.trunc(fix.timestamp)
            });
          }
          if (fixWaiter) { const waiter=fixWaiter; fixWaiter=null; clearTimeout(waiter.timeout); waiter.resolve(fix); }
          else if (Math.trunc(fix.timestamp)>Math.trunc(latestFix?.timestamp || 0)) latestFix=fix;
        }, error => {
          if (error?.code===1) { pause(describeError(error)+' You may also request manual arrival confirmation.',true); return; }
          message(describeError(error)+' Waiting for a fresh GPS fix.',true);
        }, {enableHighAccuracy:true,maximumAge:0,timeout:15000});
      } catch(error) { pause(describeError(error),true); }
    }
    async function verify(attempt) {
      if (!config.statusEndpoint) return true;
      const request=new AbortController(); statusRequest=request;
      const timeout=setTimeout(()=>request.abort(),12000);
      try {
        const response=await fetch(config.statusEndpoint+'?id='+config.bookingId,{cache:'no-store',signal:request.signal});
        if (stopped || paused || attempt!==generation) return false;
        if (response.status===401 || response.status===403) { stop('Location authorization ended. Sign in again if needed.'); return false; }
        if (!response.ok) throw Error('Booking status could not be verified.');
        const data=await response.json();
        config.onStatus?.(data);
        if (!data.success || data.booking_id!==config.bookingId || data.cancellation_hold!==false || data.tracking_eligible!==true || data.status!=='accepted' || data.travel_started_at_ms!==config.travelSessionMs) {
          if (data.success && (data.cancellation_hold===true || data.tracking_eligible===false || data.status!=='accepted')) stop('Location sharing ended for this booking.');
          else pause('Booking eligibility could not be verified. Retry location access.');
          return false;
        }
        return true;
      } catch(error) { if (!stopped && !paused && attempt===generation) pause('Booking eligibility could not be verified. Check your connection and retry.'); return false; }
      finally { clearTimeout(timeout); if (statusRequest===request) statusRequest=null; }
    }
    function checkStatus() {
      if (!config.statusEndpoint || stopped || paused || !visible() || !online()) return;
      const attempt=generation;
      verify(attempt).then(ok=>{ if (ok && attempt===generation) statusTimer=setTimeout(checkStatus,3000); });
    }
    function validate(fix) {
      const {latitude:lat,longitude:lng,accuracy} = fix.coords || {}, timestamp = Math.trunc(fix.timestamp);
      if (![lat,lng,accuracy,timestamp].every(Number.isFinite) || Math.abs(lat)>90 || Math.abs(lng)>180) throw Error('GPS returned invalid coordinates. Retry location access.');
      if (accuracy <= 0 || accuracy > maxAccuracy) throw Error(`GPS accuracy is too low. Move outdoors for ${maxAccuracy} m or better accuracy, or request manual arrival confirmation.`);
      if (timestamp < config.travelSessionMs || timestamp > Date.now() || Date.now()-timestamp > maxAge) throw Error('GPS reading is outdated or its timestamp is invalid. Wait for a fresh fix and check your device clock.');
      return {lat,lng,accuracy,timestamp};
    }
    async function send(body, attempt) {
      const request = new AbortController(); controller = request;
      let onAbort, timeout;
      try {
        const aborted = new Promise((resolve,reject) => {
          onAbort = () => reject(stopped || paused || attempt !== generation ? cancelled() : Error('Location upload timed out. Retrying safely.'));
          request.signal.addEventListener('abort', onAbort, {once:true});
          timeout = setTimeout(() => request.abort(), 15000);
        });
        const network = fetch(config.endpoint,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body),signal:request.signal}).then(async response => {
          if (response.status===401 || response.status===403) return {response,result:{stop_tracking:true,error:'Location authorization ended. Refresh this selected booking and sign in again if needed.'}};
          let result; try { result=await response.json(); } catch { throw Error('Location server response is unavailable. Retrying safely.'); }
          return {response,result};
        });
        return await Promise.race([network,aborted]);
      } finally { clearTimeout(timeout); request.signal.removeEventListener('abort',onAbort); if (controller===request) controller=null; }
    }
    async function upload(usingLock) {
      if (stopped || paused || inFlight || arrivalRefreshBusy) return;
      if (!visible() || !online()) { pause(!visible() ? 'GPS paused while this page is hidden. Return to this booking to resume.' : 'You are offline. GPS will resume for this booking when the connection returns.'); return; }
      if (!usingLock && !lease()) { if (!paused) { message('Location updates are running in another tab.'); schedule(() => upload(false),interval); } return; }
      if (now()-lastUpload < interval) { schedule(() => upload(usingLock),interval-(now()-lastUpload)); return; }
      const attempt = generation; inFlight = true;
      try {
        if (window.isSecureContext===false) { pause('GPS requires HTTPS or a trusted localhost origin. A phone opening an HTTP PC LAN address needs a secure development origin.',true); return; }
        if (!navigator.geolocation) { pause('This browser cannot provide GPS. Use a supported secure browser or manual arrival confirmation.',true); return; }
        message('Waiting for a fresh GPS fix. Keep this booking page visible.');
        const raw=await position();
        if (stopped || paused || attempt!==generation || (!usingLock && leaseValue()?.owner!==owner)) return;
        const fix=validate(raw);
        if (fix.timestamp<=lastTimestamp) { message('Waiting for a newer GPS reading; the old fix was not uploaded again.',true); return; }
        if (!(await verify(attempt)) || stopped || paused || attempt!==generation) return;
        const {response,result}=await send({...fix,booking_id:config.bookingId,travel_started_at_ms:config.travelSessionMs,csrf_token:config.csrf},attempt);
        if (stopped || paused || attempt!==generation) return;
        if (result.stop_tracking) { stop(result.error || 'This travel session ended. Open another booking explicitly.'); return; }
        if (!response.ok || !result.success) throw Error(result.error || 'Location upload failed.');
        lastTimestamp=fix.timestamp; lastUpload=now(); lastUploadedFix=fix; failures=0;
        config.onFix?.(fix);
        message('Location sharing is active for this booking only. Keep this page visible during travel.');
      } catch(error) {
        if (stopped || paused || attempt!==generation || error.cancelled) return;
        if (error.code===1) { pause(describeError(error)+' You may also request manual arrival confirmation.',true); return; }
        failures=Math.min(failures+1,6);
        const text=error.code===2 || error.code===3 ? describeError(error) : (error.message || 'Location connection interrupted.');
        message(text+' Retrying automatically, at most once per minute after repeated errors.',true);
      } finally {
        inFlight=false;
        if (!stopped && !paused && attempt===generation) schedule(() => upload(usingLock),Math.min(interval*2**failures,60000));
      }
    }
    async function acquire() {
      if (stopped || paused) return;
      if (inFlight) { schedule(acquire,100); return; }
      const attempt=generation;
      if (config.statusEndpoint && (!(await verify(attempt)) || stopped || paused || attempt!==generation)) return;
      if (!navigator.locks?.request) { if (lease()) { watch(); upload(false); checkStatus(); } else schedule(acquire,interval); return; }
      try {
        await navigator.locks.request(key,{ifAvailable:true},async lock => {
          if (!lock || stopped || paused || attempt!==generation) { if (!stopped && !paused) message('Location updates are running in another tab.'); return; }
          const held=new Promise(resolve => { releaseLock=resolve; });
          lockHeld=true;
          watch(); checkStatus();
          upload(true); await held;
        });
        if (attempt===generation) schedule(acquire,interval);
      } catch { if (!stopped && !paused) upload(false); }
    }
    async function refreshForArrival() {
      if (stopped || paused || !visible() || !online()) {
        throw new Error('GPS sharing is paused. Keep this booking page visible and online, then retry location access.');
      }
      if (window.isSecureContext===false || !navigator.geolocation?.getCurrentPosition) {
        throw new Error('This browser cannot provide GPS. Allow location access or use manual arrival confirmation.');
      }
      const leader = navigator.locks?.request ? lockHeld : lease();
      if (!leader) throw new Error('GPS updates are not active in this tab. Return to the booking tab sharing location and retry.');
      if (arrivalRefreshBusy) throw new Error('A GPS refresh is already in progress. Wait briefly and try again.');
      arrivalRefreshBusy=true;
      const attempt=generation;
      const usingLock=Boolean(navigator.locks?.request);
      try {
        const waitUntil=Date.now()+15000;
        while(inFlight&&Date.now()<waitUntil) {
          await new Promise(resolve=>setTimeout(resolve,100));
          if(stopped||paused||attempt!==generation) throw new Error('GPS refresh was interrupted. Keep this booking page visible and try again.');
        }
        if(inFlight) throw new Error('A GPS upload is still in progress. Wait briefly and try again.');
        const receivedAge=now()-lastUpload;
        const fixAge=lastUploadedFix ? Date.now()-lastUploadedFix.timestamp : Infinity;
        if(lastUploadedFix&&receivedAge>=0&&receivedAge<50000&&fixAge>=0&&fixAge<50000
          &&lastUploadedFix.timestamp>=config.travelSessionMs) {
          if(!(await verify(attempt))||stopped||paused||attempt!==generation) {
            throw new Error('Booking eligibility could not be verified. Retry location access before confirming arrival.');
          }
          return;
        }
        const raw=await new Promise((resolve,reject)=>navigator.geolocation.getCurrentPosition(resolve,reject,
          {enableHighAccuracy:true,maximumAge:0,timeout:15000}));
        if(stopped||paused||attempt!==generation) throw new Error('GPS refresh was interrupted. Keep this booking page visible and try again.');
        const fix=validate(raw);
        if(fix.timestamp<=lastTimestamp) throw new Error('Your device has not provided a newer GPS fix yet. Wait for a fresh update or use manual arrival confirmation.');
        if(!(await verify(attempt))||stopped||paused||attempt!==generation) {
          throw new Error('Booking eligibility could not be verified. Retry location access before confirming arrival.');
        }
        const {response,result}=await send({...fix,booking_id:config.bookingId,travel_started_at_ms:config.travelSessionMs,csrf_token:config.csrf},attempt);
        if(stopped||paused||attempt!==generation) throw new Error('GPS refresh was interrupted. Keep this booking page visible and try again.');
        if(result.stop_tracking) {
          stop(result.error||'This travel session ended. Open another booking explicitly.');
          throw new Error(result.error||'This travel session ended. Refresh the booking before confirming arrival.');
        }
        if(!response.ok||!result.success) throw new Error(result.error||'Could not save a fresh GPS fix. Retry location access.');
        lastTimestamp=fix.timestamp;lastUpload=now();lastUploadedFix=fix;failures=0;
        config.onFix?.(fix);
        message('Location sharing is active for this booking only. Keep this page visible during travel.');
      } catch(error) {
        if(error?.code) throw new Error(describeError(error)+' Retry location access or use manual arrival confirmation.');
        throw error;
      } finally {
        arrivalRefreshBusy=false;
        if(!stopped&&!paused&&attempt===generation) schedule(()=>upload(usingLock),interval);
      }
    }
    function retry() {
      if (stopped) return false;
      invalidate(); permissionBlocked=false; failures=0; paused=false;
      if (!visible() || !online()) { pause(!visible() ? 'Return to this booking tab to resume GPS.' : 'Offline. Location access will resume when your connection returns.'); return false; }
      schedule(acquire,0); return true;
    }
    const control=Object.freeze({stop,retry,refreshForArrival,isStopped:()=>stopped});
    instances.set(config.workerId,{identity,control});
    config.retryElement?.addEventListener('click',retry);
    window.addEventListener('pagehide',() => stop(),{once:true});
    window.addEventListener('pageshow',event => { if (event.persisted) window.location.reload(); });
    window.addEventListener('offline',() => { if (!stopped) pause('Offline. GPS sharing is paused and will resume for this booking when connected.'); });
    window.addEventListener('online',() => { if (!stopped && !permissionBlocked) retry(); });
    doc?.addEventListener('visibilitychange',() => {
      if (stopped) return;
      if (!visible()) pause('GPS paused while this booking page is hidden. Background or locked-screen updates are not guaranteed.',permissionBlocked);
      else if (!permissionBlocked) retry();
    });
    window.addEventListener('storage',event => { if (event.key===key && !navigator.locks?.request && !inFlight && !stopped && !paused) schedule(acquire,interval); });
    if (!stopped && navigator.permissions?.query) navigator.permissions.query({name:'geolocation'}).then(permission => {
      permission.addEventListener('change',() => { if (permission.state==='granted' && permissionBlocked) retry(); });
    }).catch(() => {});
    if (!stopped) {
      if (!visible() || !online()) pause(!visible() ? 'Return to this booking page to start GPS.' : 'Offline. GPS will resume when connected.');
      else acquire();
    } else message(config.disabledMessage || 'Location sharing starts only after authorized travel.');
    return control;
  }
  return {start,describeError};
})();
