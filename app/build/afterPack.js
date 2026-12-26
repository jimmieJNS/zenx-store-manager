const fs=require('fs'); const path=require('path');
const ResEdit=require('resedit');
exports.default=async function(context){
  if(context.electronPlatformName!=='win32') return;
  const exe=path.join(context.appOutDir, context.packager.appInfo.productFilename+'.exe');
  const ico=path.join(__dirname,'icon.ico');
  const exeObj=ResEdit.NtExecutable.from(fs.readFileSync(exe));
  const res=ResEdit.NtExecutableResource.from(exeObj);
  const iconFile=ResEdit.Data.IconFile.from(fs.readFileSync(ico));
  ResEdit.Resource.IconGroupEntry.replaceIconsForResource(res.entries,1,1033,iconFile.icons.map(i=>i.data));
  res.outputResource(exeObj);
  fs.writeFileSync(exe,Buffer.from(exeObj.generate()));
  console.log('  \u2022 embedded Store Manager icon into',exe);
};
