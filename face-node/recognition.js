'use strict';
const fs = require('node:fs');
const path = require('node:path');
const {createHash} = require('node:crypto');
const sharp = require('sharp');
const ort = require('onnxruntime-web/wasm');

ort.env.wasm.numThreads = 1;
sharp.cache(false);
sharp.concurrency(1);
const modelHash = '9cc6e4a75f0e2bf0b1aed94578f144d15175f357bdc05e815e5c4a02b319eb4f';
const reference = [[38.2946,51.6963],[73.5318,51.5014],[56.0252,71.7366],[41.5493,92.3655],[70.7299,92.2041]];
const size = 640, plane = size * size;
class CaptureError extends Error {
  constructor(code,message) { super(message); this.code = code; }
}
async function model(file, hash) {
  const bytes = fs.readFileSync(path.join(process.env.WEIGHTS_DIR || path.join(__dirname,'models'),file));
  if (createHash('sha256').update(bytes).digest('hex') !== hash) throw Error('Unexpected model: '+file);
  return ort.InferenceSession.create(bytes,{executionProviders:['wasm']});
}
async function load() {
  const detector = await model('face_detection_yunet_2023mar.onnx','8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4');
  const recognizer = await model('w600k_mbf.onnx',modelHash);
  return async function extract(buffer) {
    let data, info;
    try {
      const image = sharp(buffer,{limitInputPixels:25000000,failOn:'error'});
      const meta = await image.metadata();
      if (!['jpeg','png','webp'].includes(meta.format) || meta.pages>1) throw Error();
      ({data,info} = await image.rotate().resize(size,size,{fit:'inside',withoutEnlargement:true})
        .removeAlpha().toColourspace('srgb').raw().toBuffer({resolveWithObject:true}));
    } catch {
      throw new CaptureError('IMAGE_INVALID','Capture a clear JPEG, PNG or WebP photo.');
    }
    const {width:w,height:h} = info;
    const input = new Float32Array(plane*3);
    for(let y=0;y<h;y++) for(let x=0;x<w;x++){
      const i=y*size+x,j=(y*w+x)*3;
      input[i]=data[j+2]; input[i+plane]=data[j+1]; input[i+2*plane]=data[j];
    }
    const out=await detector.run({input:new ort.Tensor('float32',input,[1,3,size,size])});
    const face=oneFace(out,w,h);
    const aligned=align(data,w,h,face.points);
    const result=await recognizer.run({[recognizer.inputNames[0]]:new ort.Tensor('float32',aligned,[1,3,112,112])});
    const embedding=result[recognizer.outputNames[0]].data;
    const norm=Math.hypot(...embedding);
    if(embedding.length!==512 || !Number.isFinite(norm) || norm<1e-8) throw Error('Invalid model output');
    return Float32Array.from(embedding,v=>v/norm);
  };
}

// Decode the three YuNet feature maps. Suppress overlapping detections of the same face.
function oneFace(out,w,h) {
  const candidates=[];
  for(const s of [8,16,32]){
    const cls=out['cls_'+s].data,obj=out['obj_'+s].data,b=out['bbox_'+s].data,k=out['kps_'+s].data;
    for(let i=0;i<cls.length;i++){
      const score=Math.sqrt(Math.max(0,Math.min(1,cls[i]))*Math.max(0,Math.min(1,obj[i])));
      if(!(score>=.60)) continue;
      const x=i%(size/s), y=Math.floor(i/(size/s));
      const width=Math.exp(b[4*i+2])*s,height=Math.exp(b[4*i+3])*s;
      const left=(x+b[4*i])*s-width/2,top=(y+b[4*i+1])*s-height/2;
      const points=reference.map((_,j)=>[(x+k[10*i+2*j])*s,(y+k[10*i+2*j+1])*s]);
      candidates.push({score,left,top,width,height,points});
    }
  }
  if(!candidates.length) throw new CaptureError('NO_FACE','No face detected. Look directly at the camera.');
  const [a,...others]=candidates.sort((a,b)=>b.score-a.score);
  for(const b of others){
    const overlap=(pos,len)=>Math.max(0,Math.min(a[pos]+a[len],b[pos]+b[len])-Math.max(a[pos],b[pos]));
    const area=overlap('left','width')*overlap('top','height');
    if(area/(a.width*a.height+b.width*b.height-area)<.3)
      throw new CaptureError('MULTIPLE_FACES_DETECTED','Only one person may be in the frame.');
  }
  if(a.width<45 || a.height<45) throw new CaptureError('FACE_TOO_SMALL','Move closer to the camera.');
  if(a.points.some(([x,y])=>!(x>=0&&x<w&&y>=0&&y<h)) || a.left<-.15*a.width || a.top<-.15*a.height ||
     a.left+.85*a.width>w || a.top+.85*a.height>h)
    throw new CaptureError('FACE_CLIPPED','Keep your full face in the frame.');
  const [l,r,n,m1,m2]=a.points,dist=Math.hypot(r[0]-l[0],r[1]-l[1]);
  const eyeY=(l[1]+r[1])/2,span=(m1[1]+m2[1])/2-eyeY;
  if(dist<10 || span<10 || Math.abs(Math.atan2(r[1]-l[1],r[0]-l[0]))>25*Math.PI/180 ||
    Math.abs(n[0]-(l[0]+r[0])/2)*90/dist>28 || Math.abs((n[1]-eyeY)/span-.45)*80>25)
    throw new CaptureError('INVALID_POSE','Look straight at the camera.');
  return a;
}

// Fit a similarity transform from the canonical ArcFace points back to image coordinates.
function align(rgb,w,h,points) {
  const center=p=>[0,1].map(d=>p.reduce((s,q)=>s+q[d],0)/5);
  const [u,v]=center(reference),[cx,cy]=center(points);
  let a=0,b=0,den=0;
  reference.forEach(([px,py],i)=>{
    const x=px-u,y=py-v,dx=points[i][0]-cx,dy=points[i][1]-cy;
    a+=x*dx+y*dy; b+=x*dy-y*dx; den+=x*x+y*y;
  });
  a/=den; b/=den;
  const pixels=112*112, tensor=new Float32Array(pixels*3), gray=new Float32Array(pixels);
  let sum=0;
  for(let y=0;y<112;y++) for(let x=0;x<112;x++){
    const i=y*112+x;
    const sx=Math.max(0,Math.min(w-1.001,cx+a*(x-u)-b*(y-v)));
    const sy=Math.max(0,Math.min(h-1.001,cy+b*(x-u)+a*(y-v)));
    const j=(Math.floor(sy)*w+Math.floor(sx))*3,dx=sx%1,dy=sy%1;
    for(let c=0;c<3;c++){
      const q=j+c,t=q+3*w;
      const val=(1-dy)*((1-dx)*rgb[q]+dx*rgb[q+3])+dy*((1-dx)*rgb[t]+dx*rgb[t+3]);
      tensor[i+c*pixels]=(val-127.5)/128;
      gray[i]+=val*[.299,.587,.114][c];
    }
    sum+=gray[i];
  }
  if(sum/pixels<35 || sum/pixels>230) throw new CaptureError('LIGHTING','Use even lighting on your face.');
  let energy=0;
  for(let y=1;y<111;y++) for(let x=1;x<111;x++){
    const i=y*112+x;
    energy+=(gray[i-1]+gray[i+1]+gray[i-112]+gray[i+112]-4*gray[i])**2;
  }
  if(energy/12100<18) throw new CaptureError('BLUR','Hold still and retake the photo.');
  return tensor;
}

module.exports={load,modelHash,CaptureError};
