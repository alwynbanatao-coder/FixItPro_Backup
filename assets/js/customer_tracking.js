/* Poll one fixed booking. Server epochs + monotonic elapsed time drive freshness. */
window.FixItCustomerTracking = (() => {
  const instances = new Map();
  function start(options) {
    const config=Object.freeze({...options});
    if (instances.has(config.bookingId)) return instances.get(config.bookingId);
    const doc=typeof document==='undefined'?null:document;
    const now=()=>typeof performance==='undefined'?Date.now():performance.now();
    const interval=Math.max(3000,Number(config.intervalMs)||3000);
    const statusInterval=Math.max(3000,Number(config.statusIntervalMs)||15000);
    let stopped=false, generation=0, locationBusy=false, statusBusy=false;
    let locationTimer, statusTimer, expiryTimer, reloadTimer, locationRequest, statusRequest;
    let locationFailures=0, statusFailures=0, state='waiting', note='', metadata=null, freshUntil=0, releaseBoundary=0, verificationNeeded=false, lastFixTimestamp=0;
    let lifecycleFingerprint=typeof config.lifecycleFingerprint==='string'?config.lifecycleFingerprint:null;
    const visible=()=>!doc?.hidden, online=()=>navigator.onLine!==false;
    function render() {
      const details={...metadata,age_ms:metadata?Math.max(0,metadata.initialAge+now()-metadata.observed):null,message:note,statusError:statusFailures>0};
      config.onState?.(state,details);
      if(config.retryElement)config.retryElement.disabled=stopped||locationBusy;
    }
    function clearTimers() { clearTimeout(locationTimer);clearTimeout(statusTimer);clearTimeout(expiryTimer); }
    function invalidate() { generation++;clearTimers();locationRequest?.abort();statusRequest?.abort(); }
    function clearLocation() { metadata=null;freshUntil=0;clearTimeout(expiryTimer); }
    function stop(message='Tracking ended',reload=false) {
      if(stopped)return;stopped=true;invalidate();clearLocation();clearInterval(heartbeat);state='ended';note=message;render();
      if(reload)reloadTimer=setTimeout(()=>config.reload?.(),2000);
    }
    function unavailable(message) { clearLocation();state='unavailable';note=message;render(); }
    function suppress(message) {
      verificationNeeded=true;invalidate();unavailable(message);scheduleStatus();
    }
    function scheduleLocation() { clearTimeout(locationTimer);if(!stopped&&visible()&&online())locationTimer=setTimeout(pollLocation,Math.min(interval*2**locationFailures,60000)); }
    function scheduleStatus() { clearTimeout(statusTimer);if(!stopped&&visible()&&online())statusTimer=setTimeout(pollStatus,Math.min(statusInterval*2**statusFailures,60000)); }
    async function request(url,kind,attempt) {
      const controller=new AbortController();if(kind==='location')locationRequest=controller;else statusRequest=controller;
      let timeout,onAbort;
      try {
        const aborted=new Promise((resolve,reject)=>{
          onAbort=()=>reject(Object.assign(Error('Tracking request timed out.'),{cancelled:stopped||attempt!==generation}));
          controller.signal.addEventListener('abort',onAbort,{once:true});timeout=setTimeout(()=>controller.abort(),12000);
        });
        const network=fetch(url,{cache:'no-store',signal:controller.signal}).then(async response=>{
          if(response.status===401||response.status===403)return{revoked:true};
          let data;try{data=await response.json();}catch{throw Error('Tracking response unavailable.');}
          if(!response.ok||!data.success)throw Error('Tracking service unavailable.');return data;
        });
        return await Promise.race([network,aborted]);
      } finally {
        clearTimeout(timeout);controller.signal.removeEventListener('abort',onAbort);
        if(kind==='location'&&locationRequest===controller)locationRequest=null;
        if(kind==='status'&&statusRequest===controller)statusRequest=null;
      }
    }
    function acceptLocation(data,roundTrip) {
      if(data.state==='cancellation_hold'){stop('Location sharing is paused during cancellation review.',true);return;}
      if(data.state==='tracking_ended'){stop('Tracking ended for this booking.',true);return;}
      if(verificationNeeded)return;
      if(data.state!=='live') {
        clearTimeout(expiryTimer);
        const receipt=Date.parse(data.updated_at);
        if(Number.isFinite(receipt)&&Number.isFinite(data.server_time_ms))metadata={updated_at:data.updated_at,accuracy_m:null,initialAge:Math.max(0,data.server_time_ms-receipt+roundTrip),observed:now()};
        if(data.state==='waiting_for_location'){state='waiting';note='The worker is on the way. The map will show their location after a GPS update arrives.';}
        else {state='stale';note='The last GPS update is outdated or too inaccurate to show. The map will update when a usable location arrives.';}
        render();return;
      }
      const values=[data.lat,data.lng,data.accuracy_m,data.server_time_ms,data.received_at_ms,data.fix_timestamp_ms,data.valid_until_ms,data.tracking_release_ms];
      if(data.booking_id!==config.bookingId||data.travel_started_at_ms!==config.travelSessionMs||!values.every(Number.isFinite)
        ||Math.abs(data.lat)>90||Math.abs(data.lng)>180||data.accuracy_m<=0||data.accuracy_m>(config.maxAccuracy||50)
        ||data.tracking_release_ms<releaseBoundary||data.fix_timestamp_ms<=data.tracking_release_ms
        ||data.fix_timestamp_ms<config.travelSessionMs||data.fix_timestamp_ms>data.server_time_ms||data.received_at_ms>data.server_time_ms) {
        suppress('We couldn’t verify the worker’s location. Retrying automatically.');return;
      }
      releaseBoundary=data.tracking_release_ms;
      const expires=Math.min(data.valid_until_ms,data.fix_timestamp_ms+60000,data.received_at_ms+60000);
      const remaining=expires-data.server_time_ms-roundTrip;
      metadata={updated_at:data.updated_at,accuracy_m:data.accuracy_m,initialAge:data.server_time_ms-data.received_at_ms+roundTrip,observed:now()};
      clearTimeout(expiryTimer);
      if(remaining<=0){state='stale';note='The last GPS update is outdated. Waiting for a new update.';render();return;}
      if(data.fix_timestamp_ms<lastFixTimestamp){suppress('An older GPS response was rejected. Rechecking tracking authorization.');return;}
      freshUntil=now()+remaining;state='live';note='';
      if(data.fix_timestamp_ms>lastFixTimestamp){lastFixTimestamp=data.fix_timestamp_ms;config.onLocation?.(data);}
      render();
      expiryTimer=setTimeout(()=>{if(!stopped&&state==='live'){state='stale';note='The last GPS update is outdated. Waiting for a new update.';render();}},remaining);
    }
    async function pollLocation() {
      if(stopped||locationBusy||!visible()||!online())return;
      clearTimeout(locationTimer);locationBusy=true;const attempt=generation,started=now();render();
      try {
        const data=await request(config.endpoint+'?booking_id='+config.bookingId,'location',attempt);
        if(stopped||attempt!==generation||!visible())return;
        if(data.revoked){stop('Tracking authorization ended. Sign in again if needed.');return;}
        locationFailures=0;acceptLocation(data,now()-started);
      } catch(error) {
        if(stopped||attempt!==generation||error.cancelled)return;
        locationFailures=Math.min(locationFailures+1,6);suppress('Couldn’t load the location update. Check your connection. Retrying automatically.');
        if(locationFailures===1&&!statusBusy){clearTimeout(statusTimer);statusTimer=setTimeout(pollStatus,0);}
      } finally {locationBusy=false;if(attempt===generation){render();scheduleLocation();}}
    }
    async function pollStatus() {
      if(stopped||statusBusy||!visible()||!online())return;
      clearTimeout(statusTimer);statusBusy=true;const attempt=generation;
      try {
        const data=await request(config.statusEndpoint+'?id='+config.bookingId,'status',attempt);
        if(stopped||attempt!==generation||!visible())return;
        if(data.revoked){stop('Tracking authorization ended.');return;}
        statusFailures=0;
        if(data.cancellation_hold===true){stop('Location sharing is paused during cancellation review.',true);return;}
        if(data.booking_id!==config.bookingId||data.cancellation_hold!==false||typeof data.tracking_eligible!=='boolean'
          ||!Number.isFinite(data.tracking_release_ms)||data.tracking_release_ms<releaseBoundary) {
          statusFailures=1;suppress('Location authorization could not be verified. Retrying automatically.');return;
        }
        if(typeof data.lifecycle_fingerprint==='string') {
          if(lifecycleFingerprint!==null&&data.lifecycle_fingerprint!==lifecycleFingerprint&&!config.inPlaceLifecycle){config.reload?.();return;}
          lifecycleFingerprint=data.lifecycle_fingerprint;
        }
        config.onStatus?.(data);
        if(!data.tracking_eligible){stop('Tracking authorization ended for this booking.',true);return;}
        if(data.status!==config.bookingStatus||!data.travel_started_at||data.travel_started_at_ms!==config.travelSessionMs){stop('Tracking ended for this booking.',true);return;}
        if(data.arrival_request_state!==config.requestState){stop('Refreshing this booking’s confirmation request.');config.reload?.();return;}
        if(verificationNeeded||data.tracking_release_ms>releaseBoundary){
          releaseBoundary=data.tracking_release_ms;verificationNeeded=false;invalidate();clearLocation();
          state='waiting';note='Waiting for a new GPS update from the worker.';render();
          locationTimer=setTimeout(pollLocation,0);scheduleStatus();
        } else render();
      }catch(error){if(!stopped&&attempt===generation&&!error.cancelled){
        statusFailures=Math.min(statusFailures+1,6);suppress('Couldn’t load the booking status. Check your connection. Retrying automatically.');
      }}
      finally{statusBusy=false;if(attempt===generation)scheduleStatus();}
    }
    function pause(message) { verificationNeeded=true;invalidate();unavailable(message); }
    function refresh() {
      if(stopped||locationBusy||statusBusy)return false;
      locationFailures=0;statusFailures=0;
      if(!visible()||!online()){pause(!visible()?'Tracking paused while this tab is hidden.':'You’re offline. Tracking will resume when you reconnect.');return false;}
      clearTimeout(locationTimer);clearTimeout(statusTimer);
      if(!verificationNeeded)locationTimer=setTimeout(pollLocation,0);
      statusTimer=setTimeout(pollStatus,0);return true;
    }
    const heartbeat=setInterval(()=>{if(stopped)return;if(state==='live'&&now()>=freshUntil){state='stale';note='The last GPS update is outdated. Waiting for a new update.';}render();},5000);
    const control=Object.freeze({refresh,stop,isStopped:()=>stopped});instances.set(config.bookingId,control);
    config.retryElement?.addEventListener('click',refresh);
    doc?.addEventListener('visibilitychange',()=>{if(stopped)return;if(!visible())pause('Tracking paused while this tab is hidden.');else setTimeout(refresh,0);});
    window.addEventListener('offline',()=>{if(!stopped)pause('You’re offline. Tracking will resume when you reconnect.');});
    window.addEventListener('online',()=>{if(!stopped)setTimeout(refresh,0);});
    window.addEventListener('pagehide',()=>{stop('Tracking paused after leaving this page.');clearInterval(heartbeat);clearTimeout(reloadTimer);},{once:true});
    window.addEventListener('pageshow',event=>{if(event.persisted)config.reload?.();});
    render();if(visible()&&online()){pollLocation();statusTimer=setTimeout(pollStatus,Math.min(8000,statusInterval));}else pause(!visible()?'Return to this booking tab to load tracking.':'You’re offline. Tracking will resume when you reconnect.');
    return control;
  }
  return {start};
})();
