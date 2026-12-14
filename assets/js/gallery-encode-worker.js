// GA47: one background thread of the desktop upload pool; makes the WebP derivatives for one photo at a time.
import { createEncoder } from '/wedding/assets/js/gallery-encode.js';
const ready = createEncoder();
ready.then(() => self.postMessage({ ready: true }), error => self.postMessage({ ready: false, error: String(error?.message || error) }));
self.onmessage = async event => {
  const { id, file } = event.data;
  try { const encoder = await ready; self.postMessage({ id, out: await encoder.process(file) }); }
  catch (error) { self.postMessage({ id, error: error?.message || '照片處理失敗' }); }
};
