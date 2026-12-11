const fs=require('fs'),vm=require('vm'),assert=require('assert/strict');
const source=fs.readFileSync(require('path').join(__dirname,'../assets/js/worker_location.js'),'utf8');
const flush=async()=>{for(let i=0;i<15;i++)await Promise.resolve();};
function world(withLocks=true){
 const held=new Set(),storage=new Map();let uid=0;
 const locks={request:async(key,options,callback)=>{
  if(held.has(key))return callback(null);
  held.add(key);try{return await callback({name:key});}finally{held.delete(key);}
 }};
 return function tab(response={success:true}){
  const timers=new Map(),listeners={},fixes=[],uploads=[];let tid=0,clock=0;
  const context=vm.createContext({console,Date,Math,JSON,Object,Number,String,Promise,AbortController,performance:{now:()=>clock},
   crypto:{randomUUID:()=>String(++uid)},localStorage:{getItem:key=>storage.get(key)||null,setItem:(key,v)=>storage.set(key,v),removeItem:key=>storage.delete(key)},
   setTimeout:(fn,ms)=>{timers.set(++tid,{fn,ms});return tid;},clearTimeout:id=>timers.delete(id),
   navigator:{...(withLocks?{locks}:{}),geolocation:{getCurrentPosition:(ok,fail)=>fixes.push({ok,fail})}},
   window:{addEventListener:(name,fn)=>{listeners[name]=fn;}},
   fetch:async(url,options)=>{uploads.push(JSON.parse(options.body));return{ok:true,status:200,json:async()=>response};}
  });vm.runInContext(source,context);
  const options={workerId:7,bookingId:1,travelSessionMs:111,enabled:true,intervalMs:10000,endpoint:'/api/geofence.php',csrf:'synthetic',statusElement:{textContent:''}};
  return{options,fixes,uploads,timers,listeners,start:()=>context.window.FixItWorkerLocation.start(options),advance:ms=>{clock+=ms;},tick:()=>{const entry=[...timers.entries()].find(([,v])=>v.ms!==15000);if(entry){clock+=entry[1].ms;timers.delete(entry[0]);entry[1].fn();}},fix:()=>fixes.shift()?.ok({timestamp:Date.now(),coords:{latitude:10.67,longitude:122.95,accuracy:10}})};
 };
}
(async()=>{
 const make=world(),a=make(),b=make();b.options.bookingId=2;b.options.travelSessionMs=222;
 const ca=a.start(),cb=b.start();await flush();assert.equal(a.fixes.length,1);assert.equal(b.fixes.length,0);
 a.options.bookingId=999;a.options.travelSessionMs=999;a.fix();await flush();
 assert.equal(a.uploads.length,1);assert.equal(a.uploads[0].booking_id,1);assert.equal(a.uploads[0].travel_started_at_ms,111);
 console.log('PASS: Web Locks permit one GPS session per worker; uploader identity is immutable');
 a.tick();assert.equal(a.fixes.length,1);ca.stop();a.fix();await flush();assert.equal(a.uploads.length,1);
 b.tick();await flush();assert.equal(b.fixes.length,1);b.fix();await flush();assert.equal(b.uploads[0].booking_id,2);cb.stop();
 console.log('PASS: page/session stop suppresses late geolocation; another configured tab can acquire leadership');
 const end=world()({success:false,stop_tracking:true,error:'Session ended'});const ce=end.start();await flush();end.fix();await flush();assert.equal(ce.isStopped(),true);assert.equal(end.timers.size,0);
 console.log('PASS: server termination stops GPS without switching bookings or scheduling another upload');
 const fallback=world(false),fa=fallback(),fb=fallback();const cfa=fa.start(),cfb=fb.start();assert.equal(fa.fixes.length,1);assert.equal(fb.fixes.length,0);cfa.stop();fa.fix();fb.tick();assert.equal(fb.fixes.length,1);fb.fix();await flush();assert.equal(fa.uploads.length,0);assert.equal(fb.uploads.length,1);cfb.stop();
 console.log('PASS: storage lease fallback coordinates tabs and rejects a stopped leader callback');
 const disabled=world()();disabled.options.enabled=false;disabled.start();await flush();assert.equal(disabled.fixes.length,0);
 const presence=world()();presence.options.bookingId=0;presence.options.travelSessionMs=0;const cp=presence.start();await flush();assert.equal(presence.fixes.length,0);assert.equal(presence.uploads.length,0);cp.stop();
 console.log('PASS: inactive and idle presence pages start no GPS; availability does not start location sharing');
 const refreshWorld=world(),refreshTab=refreshWorld(),refreshControl=refreshTab.start();await flush();refreshTab.fix();await flush();assert.equal(refreshTab.uploads.length,1);
 await refreshControl.refreshForArrival();assert.equal(refreshTab.fixes.length,0);refreshTab.advance(50000);
 await new Promise(resolve=>setTimeout(resolve,2));const arrivalRefresh=refreshControl.refreshForArrival();await flush();assert.equal(refreshTab.fixes.length,1);refreshTab.fix();await arrivalRefresh;
 assert.equal(refreshTab.uploads.length,2);assert.ok(refreshTab.uploads[1].timestamp>refreshTab.uploads[0].timestamp);assert.equal(refreshTab.uploads[1].booking_id,1);refreshControl.stop();
 console.log('PASS: arrival confirmation captures and uploads a new GPS fix before submission');
})().catch(error=>{console.error(error.message);process.exitCode=1;});
