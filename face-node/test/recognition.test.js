'use strict';
const test=require('node:test');
const assert=require('node:assert/strict');
const crypto=require('node:crypto');
const fs=require('node:fs');
const path=require('node:path');
const sharp=require('sharp');
const {load}=require('../recognition');
const {createApp}=require('../server');

test('model, identity binding and upload checks',{skip: !process.env.QA_SAMPLES},async t=>{
 const key=()=>crypto.randomBytes(32).toString('hex');
 const api=key(),extract=await load();
 const app=createApp(extract,api,key());
 const server=app.listen(0,'127.0.0.1');
 await require('node:events').once(server,'listening');
 t.after(()=>server.close());
 const url='http://127.0.0.1:'+server.address().port;
 const sample=file=>fs.readFileSync(path.join(process.env.QA_SAMPLES,file+'.jpg'));
 const id='wp_1_01234567890123456789';
 async function post(route,photo,fields){
   const body=new FormData();
   for(const [k,v] of Object.entries(fields))body.append(k,v);
   body.append('file',new Blob([photo]),'photo.jpg');
   const r=await fetch(url+route,{method:'POST',headers:{'X-API-Key':api},body});
   return r.json();
 }
 const ref=sample('007_B');
 const enroll='/v1/users/'+id+'/face';
 assert.equal((await post(enroll,ref,{})).error.code,'CONSENT_REQUIRED');
 const {template}=await post(enroll,ref,{consent:'true'});
 assert.equal(template.length,2768);
 const match=(img,target=id,value=template)=>post('/v1/faces/identify',img,{target_user_id:target,template:value});
 assert.equal((await match(sample('008_B'))).decision,'matched');
 assert.equal((await match(sample('009_C'))).decision,'unknown');
 assert.equal((await match(ref,id.replace('_1_','_2_'))).error.code,'REFERENCE_INVALID');
 assert.equal((await match(ref,id,(template[0]==='a'?'b':'a')+template.slice(1))).error.code,'REFERENCE_INVALID');
 await assert.rejects(extract(Buffer.from('not an image')),{code:'IMAGE_INVALID'});
 const blank=await sharp({create:{width:640,height:480,channels:3,background:'white'}}).png().toBuffer();
 await assert.rejects(extract(blank),{code:'NO_FACE'});
 const photo=await sharp(ref).resize(320,480,{fit:'contain'}).png().toBuffer();
 const group=await sharp(blank).composite([{input:photo,left:0,top:0},{input:photo,left:320,top:0}]).png().toBuffer();
 await assert.rejects(extract(group),{code:'MULTIPLE_FACES_DETECTED'});
});
