const { contextBridge, ipcRenderer } = require('electron');
contextBridge.exposeInMainWorld('zenx', {
  loadProfile: () => ipcRenderer.invoke('profile:load'),
  saveProfile: p => ipcRenderer.invoke('profile:save', p),
  api: opts => ipcRenderer.invoke('api', opts),
  saveFile: opts => ipcRenderer.invoke('file:save', opts),
  openFile: () => ipcRenderer.invoke('file:open'),
  openImage: () => ipcRenderer.invoke('file:openImage'),
  openImages: () => ipcRenderer.invoke('file:openImages'),
  licenseVerify: key => ipcRenderer.invoke('license:verify', key),
  licenseLoad: () => ipcRenderer.invoke('license:load'),
  licenseSave: patch => ipcRenderer.invoke('license:save', patch),
  openExternal: url => ipcRenderer.invoke('shell:openExternal', url),
  openScheduler: () => ipcRenderer.invoke('shell:openScheduler'),
  scheduledDone: message => ipcRenderer.invoke('scheduled:done', message),
  createWindowsTask: time => ipcRenderer.invoke('scheduled:createWindowsTask', time),
  profilesLoad: () => ipcRenderer.invoke('profiles:load'),
  profilesSave: profiles => ipcRenderer.invoke('profiles:save', profiles),
  secretsGet: key => ipcRenderer.invoke('secrets:get', key),
  secretsSet: (key, value) => ipcRenderer.invoke('secrets:set', key, value),
  fetchText: url => ipcRenderer.invoke('fetch:text', url),
  promptSync: (message, value) => ipcRenderer.sendSync('zenx:prompt', String(message || ''), value == null ? '' : String(value)),
  platform: process.platform
});
