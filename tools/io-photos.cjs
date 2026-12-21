// Offline only. Never writes supplier media or touches the daily offers service.
const fs=require('node:fs'), path=require('node:path'), hash=b=>require('node:crypto').createHash('sha256').update(b).digest('hex');
const sharp=require('sharp'), {DatabaseSync}=require('node:sqlite');
const dir=path.resolve(process.env.IO_LOCAL_DIR||'../Net-Bazar.kz/data/suppliers/site');
const dest=path.resolve(process.env.IO_REVIEW_DIR||'storage/app/private/io-photo-review'), version='io5';
const mode=process.argv[2]||'dry-run', id=process.argv[3];
const log=(record)=>fs.appendFileSync(dest+'/events.jsonl',JSON.stringify({at:new Date().toISOString(),mode,...record})+'\n');
const size=800,N=size*size;
function inventory(){
 const db=new DatabaseSync(path.join(dir,'local.sqlite'),{readOnly:true});
 const rows=db.prepare("SELECT id,images FROM items WHERE supplier='io' AND missing=0 ORDER BY id").all();db.close();
 const files=new Map();let refs=0,empty=0,listed=0;
 for(const row of rows){
  const images=Object.values(JSON.parse(row.images));
  if(!images.length)empty++;
  for(const f of images){
   if(!/^[a-f0-9]{64}\.(jpe?g|png|webp)$/i.test(f.file))throw Error('invalid supplier media reference');
   const key=f.file.split('.')[0];refs++;
   if(row.id!=='4602233002637')listed++;
   const entry=files.get(key)||{key,file:f.file,ids:[]}; entry.ids.push(row.id);files.set(key,entry);
  }
 }
 return {files,products:rows.length,refs,empty,listed};
}
function source(f){
 const input=fs.readFileSync(path.join(dir,f.file));
 if(hash(input)!==f.key)throw Error('original checksum mismatch');
 return input;
}
async function decode(f){
 const {data,info}=await sharp(source(f)).removeAlpha().toColourspace('srgb').raw().toBuffer({resolveWithObject:true});
 const {width:w,height:h}=info;
 return {data,w,h};
}
// The copyright layer is anchored to the bottom right. Estimate its transmission
// from many unrelated 800px images. No text, product or background is generated.
function box(a,r){
 const b=new Float32Array(N),out=new Float32Array(N);
 for(let y=0;y<size;y++){
  let sum=0;for(let x=-r;x<size;x++){
   if(x+r<size)sum+=a[y*size+x+r];if(x>r)sum-=a[y*size+x-r-1];
   if(x>=0)b[y*size+x]=sum;
  }
 }
 for(let x=0;x<size;x++){
  let sum=0;for(let y=-r;y<size;y++){
   if(y+r<size)sum+=b[(y+r)*size+x];if(y>r)sum-=b[(y-r-1)*size+x];
   if(y>=0)out[y*size+x]=sum;
  }
 }
 return out;
}
async function calibrate(files,strong){
 const seed=readMask('mask');
 const a=new Float64Array(N);let n=0;
 for(const f of files){
  const frame=await decode(f),{data,w,h}=frame;
  if(w!==800||h!==800||(confidence(frame,seed)>.33)!==strong)continue;
  for(let i=0;i<N;i++)a[i]+=255-(data[i*3]+data[i*3+1]+data[i*3+2])/3;
  n++;
 }
 if(n<100)throw Error('insufficient calibration data');
 for(let i=0;i<N;i++)a[i]/=n;
 let weights=new Float32Array(N).fill(1),mask=Buffer.alloc(N);
 for(let pass=0;pass<5;pass++){
  const r=pass?6:10, count=box(weights,r),base=box(a.map((v,i)=>v*weights[i]),r);
  for(let i=0;i<N;i++){
   if(count[i]<4)continue;
   const diff=1-a[i]*count[i]/Math.max(1,base[i]);
   weights[i]=seed[i]<20&&Math.abs(diff)<.06?1:0;
   mask[i]=diff<.037?0:Math.min(strong?118:72,Math.round(diff*256));
  }
 }
 fs.writeFileSync(dest+(strong?'/strong.bin':'/light.bin'),mask);console.log({n,marked:mask.filter(v=>v>30).length});
}
function confidence(frame,mask){
 const {data,w,h}=frame;let contrast=0,total=0;
 for(let y=Math.max(2,h-798);y<h-2;y++)for(let x=Math.max(2,w-798);x<w-2;x++){
  const i=(y-h+800)*800+x-w+800,k=3*(y*w+x);
  if(mask[i]<48)continue;
  for(const [off,delta] of [[2,6],[-2,-6],[1600,6*w],[-1600,-6*w]]){
   if(mask[i+off]>4)continue;
   contrast+=data[k+1]-data[k+delta+1];total+=255-data[k+delta+1];
  }
 }
 return +(contrast/Math.max(total,1)).toFixed(4);
}
async function clean(frame,mask){
 const original=Buffer.from(frame.data);
 const {data,w,h}=frame;
 for(let y=Math.max(0,h-800);y<h;y++)for(let x=Math.max(0,w-800);x<w;x++){
  const i=(y-h+800)*800+x-w+800,k=3*(y*w+x),alpha=mask[i]/255;
  // On small source canvases the provider clips the overlay at both far edges.
  if(!alpha || x>=2*w-800 || y>=2*h-800)continue;
  for(let c=k;c<k+3;c++)data[c]=Math.max(0,Math.round((data[c]-255*alpha)/(1-alpha)));
  // JPEG ringing on flat fields: constrain the inverse only when nearby original
  // unmarked pixels agree in all channels. Do not interpolate across edges.
  let n=0, sums=[0,0,0],low=[255,255,255],high=[0,0,0];
  for(let dy=-4;dy<=4;dy++)for(let dx=-4;dx<=4;dx++){
   if(x+dx<0||x+dx>=w||y+dy<0||y+dy>=h||mask[i+dy*800+dx])continue;
   const j=k+3*(dy*w+dx);
   for(let c=0;c<3;c++){
    const v=original[j+c];sums[c]+=v;low[c]=Math.min(low[c],v);high[c]=Math.max(high[c],v);
   }
   n++;
  }
  if(n>=15 && high.every((v,c)=>v-low[c]<=12 && Math.abs(data[k+c]-sums[c]/n)<15)){
   for(let c=0;c<3;c++)data[k+c]=Math.round(.85*sums[c]/n+.15*data[k+c]);
  }
 }
 return sharp(data,{raw:{width:w,height:h,channels:3}}).png().toBuffer();
}
function readMask(name){
 const bytes=require('node:zlib').gunzipSync(fs.readFileSync(path.join(__dirname,'io-masks',name+'.gz')));
 if(bytes.length!==N)throw Error('invalid calibration');
 return bytes;
}
let previous=null;
async function run(){
 fs.mkdirSync(dest,{recursive:true});
 const {files,...counts}=inventory();
 if(!files.size)throw Error('empty supplier set');
 if(mode==='calibrate'){await calibrate(files.values(),false);return calibrate(files.values(),true);}
 if(!['dry-run','sample','restore','batch','new','watch'].includes(mode))throw Error('invalid mode');
 if(['batch','new','watch'].includes(mode)&&process.env.IO_PHOTOS_APPROVED!==version)throw Error('sample approval required');
 const snapshot=hash(JSON.stringify([...files.keys()]));
 const baseline=dest+'/'+version+'-existing.json';
 if(mode==='new'||mode==='watch'){
  // Never treat the pre-existing catalogue as a new import.
  if(!fs.existsSync(baseline))throw Error('dry-run baseline required');
  for(const key of JSON.parse(fs.readFileSync(baseline)))files.delete(key);
 }
 if(mode==='watch'&&snapshot===previous){setTimeout(start,300000);return;}
 const mask=readMask('mask'),strong=readMask('strong'),light=readMask('light');
 // Suppress calibration noise far from the common lettering.
 for(let i=0;i<N;i++){
  if(mask[i]<7 && strong[i]<18){strong[i]=0;light[i]=0;}
  else if(mask[i]<12 && light[i]>strong[i])light[i]=Math.round(strong[i]*.58);
 }
 const records=[],report={...counts,unique:files.size,errors:0,detected:0,processed:0,skipped:0};
 const sample=mode==='sample'?id.split(','):[];
 if(sample.length>15||sample.some(k=>!files.has(k)))throw Error('invalid sample');
 if(mode==='restore'&&!files.has(id))throw Error('unknown original');
 for(const f of files.values()){
  if(mode==='sample'&&!sample.includes(f.key)||mode==='restore'&&id!==f.key)continue;
  const file=dest+'/'+version+'-'+f.key+'.png';
  try{
   if(mode==='restore'){
    const backup=dest+'/original-'+f.file;
    const original=fs.existsSync(backup)?fs.readFileSync(backup):source(f);
    if(hash(original)!==f.key)throw Error('backup checksum mismatch');
    if(!fs.existsSync(backup))fs.writeFileSync(backup,original,{flag:'wx'});
    if(fs.existsSync(file))fs.renameSync(file,file+'.retired-'+Date.now());
    fs.writeFileSync(file+'.keep','original');log({key:f.key,status:'original restored'});continue;
   }
   if(mode!=='dry-run'&&(fs.existsSync(file)||fs.existsSync(file+'.keep'))){
    report.skipped++;continue;
   }
   const frame=await decode(f),score=confidence(frame,mask);
   const marked=score>.105;
   if(marked)report.detected++;
   const rec={...f,w:frame.w,h:frame.h,score,marked};
   if(!marked&&mode!=='dry-run')fs.writeFileSync(file+'.keep','manual review');
   if(marked&&mode!=='dry-run'){
    if(!fs.existsSync(dest+'/original-'+f.file))fs.writeFileSync(dest+'/original-'+f.file,source(f),{flag:'wx'});
    if(!/\.jpe?g$/i.test(f.file)||frame.w<768||frame.h<768||score<.18||score>.49)throw Error('unrecognized stamp or format, manual review');
    const result=await clean(frame,score>.33?strong:light);rec.residual=confidence(frame,mask);
    if(Math.abs(rec.residual)>.08)throw Error('residual watermark requires manual review');
    rec.output=hash(result);
    const temp=file+'.'+process.pid+'.tmp';
    fs.writeFileSync(temp,result,{flag:'wx'});
    fs.renameSync(temp,file);
    report.processed++;
   }
   records.push(rec);if(mode!=='dry-run')log(rec);
  }catch(e){report.errors++;log({key:f.key,error:e.message});}
 }
 if(mode==='dry-run'&&!report.errors&&!fs.existsSync(baseline)){
  fs.writeFileSync(baseline,JSON.stringify([...files.keys()]),{flag:'wx'});
 }
 if(mode==='dry-run'||records.length)fs.writeFileSync(dest+'/'+mode+'.json',JSON.stringify({report,records}));
 log({report});console.log(report);if(report.errors)process.exitCode=1;else previous=snapshot;
 if(mode==='watch')setTimeout(start,300000);
}
function start(){run().catch(e=>{console.error(e.message);process.exitCode=1;});}
start();
