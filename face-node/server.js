'use strict';
const crypto = require('node:crypto');
const express = require('express');
const multer = require('multer');
const {load,modelHash,CaptureError} = require('./recognition');

function createApp(extract, apiKey, templateKey) {
  for (const key of [apiKey,templateKey]) {
    if (typeof key !== 'string' || !/^[0-9a-f]{64}$/.test(key)) throw Error('Two separate 32-byte hex keys are required');
  }
  if(apiKey===templateKey) throw Error('Use independent keys');
  const secret=Buffer.from(templateKey,'hex');
  const api=Buffer.from(apiKey);
  const binding=id=>Buffer.from('workpulse/node-v1/'+modelHash+'/'+id);
  function seal(id,vector) {
    const iv=crypto.randomBytes(12);
    const enc=crypto.createCipheriv('aes-256-gcm',secret,iv);
    enc.setAAD(binding(id));
    const bytes=Buffer.concat([enc.update(Buffer.from(vector.buffer,vector.byteOffset,vector.byteLength)),enc.final()]);
    return Buffer.concat([iv,enc.getAuthTag(),bytes]).toString('base64');
  }
  function unseal(id,template) {
    try {
      const bytes=Buffer.from(template,'base64');
      if(bytes.length!==2076) throw Error();
      const dec=crypto.createDecipheriv('aes-256-gcm',secret,bytes.subarray(0,12));
      dec.setAAD(binding(id));
      dec.setAuthTag(bytes.subarray(12,28));
      const value=Buffer.concat([dec.update(bytes.subarray(28)),dec.final()]);
      return new Float32Array(value.buffer.slice(value.byteOffset,value.byteOffset+value.length));
    } catch {
      throw new CaptureError('REFERENCE_INVALID','Unable to read the enrolled face. Please contact HR.');
    }
  }
  const app=express();
  app.disable('x-powered-by');
  app.use((req,res,next)=>{
    res.set('Cache-Control','no-store');
    const supplied=Buffer.from(req.get('X-API-Key')||'');
    if(supplied.length!==api.length || !crypto.timingSafeEqual(supplied,api))return res.sendStatus(403);
    next();
  });
  app.get('/health/ready',(req,res)=>res.json({status:'ok',engine:'node-v1',model_loaded:true,model_checksum:modelHash}));
  const upload=multer({storage:multer.memoryStorage(),limits:{files:1,fileSize:10485760,fields:3,fieldSize:4096,parts:5}}).single('file');
  let busy=false;
  function reserve(req,res,next) {
    if(busy)return res.sendStatus(503);
    busy=true;
    let released=false,computing=false;
    const release=()=>{ if(!released){busy=false;released=true;} };
    res.once('close',()=>{ if(!computing)release(); });
    upload(req,res,async err=>{
      if(released)return;
      if(err){release();return next(err);}
      computing=true;
      try {
        const enrolling=Boolean(req.params.id);
        const id=enrolling?req.params.id:req.body?.target_user_id;
        if(!req.file || typeof id!=='string'|| !/^wp_[1-9][0-9]*_[0-9a-f]{20}$/.test(id))
          throw new CaptureError('INVALID_REQUEST','A registered employee and a fresh photo are required.');
        if(enrolling && req.body.consent!=='true')throw new CaptureError('CONSENT_REQUIRED','Consent is required.');
        const ref=enrolling?null:unseal(id,req.body.template);
        const vector=await extract(req.file.buffer);
        if(enrolling){
          res.status(201).json({status:'enrolled',user_id:id,model_checksum:modelHash,template:seal(id,vector)});
          return;
        }
        const score=Math.max(-1,Math.min(1,vector.reduce((sum,x,i)=>sum+x*ref[i],0)));
        if(!Number.isFinite(score))throw Error('Invalid similarity');
        const matched=score>=.65;
        res.json({decision:matched?'matched':'unknown',matched_user_id:matched?id:null,
          closest_candidate:{user_id:id,score},threshold_applied:.65,liveness:'not_evaluated'});
      }catch(error){next(error);}finally{release();}
    });
  }
  app.post('/v1/users/:id/face',reserve);
  app.post('/v1/faces/identify',reserve);
  app.use((error,req,res,next)=>{
    if(res.headersSent)return next(error);
    if(error instanceof CaptureError)return res.status(422).json({error:{code:error.code,message:error.message}});
    if(error instanceof multer.MulterError)return res.status(422).json({error:{code:'UPLOAD_INVALID',message:'Capture one image up to 10 MB.'}});
    res.sendStatus(503);
  });
  return app;
}
if(require.main===module){
  load().then(extract=>{
    const app=createApp(extract,process.env.FACE_API_KEY,process.env.FACE_TEMPLATE_KEY);
    const server=app.listen(Number(process.env.PORT||3000),process.env.BIND_HOST||'0.0.0.0',()=>console.log('WorkPulse face engine ready'));
    server.requestTimeout=20000;
  }).catch(error=>{console.error('Startup error:',error.message);process.exit(1);});
}
module.exports={createApp};
