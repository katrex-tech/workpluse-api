from pathlib import Path
import hashlib,sys,zipfile
base=Path(__file__).resolve().parent
if len(sys.argv)!=2: raise SystemExit("Supply the authorized model directory")
weights=Path(sys.argv[1])
files={f:(base/f).read_bytes() for f in ['server.js','recognition.js','package.json','package-lock.json','check-models.js','test/recognition.test.js']}
for name,expected in {'w600k_mbf.onnx':'9cc6e4a75f0e2bf0b1aed94578f144d15175f357bdc05e815e5c4a02b319eb4f','face_detection_yunet_2023mar.onnx':'8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4'}.items():
 data=(weights/name).read_bytes()
 if hashlib.sha256(data).hexdigest()!=expected: raise SystemExit('Unexpected weights: '+name)
 files['models/'+name]=data
with zipfile.ZipFile(base/'Node-upload.zip','x',zipfile.ZIP_DEFLATED) as z:
 for name,data in files.items():z.writestr(name,data)
print('Node-upload.zip is ready for private upload.')
