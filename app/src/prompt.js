const q = new URLSearchParams(location.search);
document.getElementById('msg').textContent = q.get('message') || '';
const input = document.getElementById('val');
input.value = q.get('value') || '';
input.focus(); input.select();
const done = v => window.zenxPrompt.send(v);
document.getElementById('ok').onclick = () => done(input.value);
document.getElementById('cancel').onclick = () => done(null);
input.addEventListener('keydown', e => {
  if (e.key === 'Enter') done(input.value);
  if (e.key === 'Escape') done(null);
});
