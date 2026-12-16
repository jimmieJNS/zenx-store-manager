const { contextBridge, ipcRenderer } = require('electron');
contextBridge.exposeInMainWorld('zenxPrompt', {
  send: value => ipcRenderer.send('zenx:prompt-result', value)
});
