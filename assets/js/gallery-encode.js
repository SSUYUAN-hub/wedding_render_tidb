// GA46: make the gallery derivatives in the administrator's browser, matching docker/gallery/process_photo.py:
// upright (EXIF orientation), no metadata, WebP full-size preview q95, medium long edge 2048 q90, thumbnail 400 q80.
// Downscaling halves step by step (like a box filter) so small sizes stay as sharp as Pillow's LANCZOS.
// Browsers that cannot encode WebP from a canvas (Safari) or cannot hold a full-size canvas use the
// WebAssembly libwebp encoder in /wedding/assets/vendor/webp/, which also works on iPhone and iPad.
const SPECS = { medium: [2048, 0.90], thumbnail: [400, 0.80] };
const PREVIEW_QUALITY = 0.95;
const STRIP_PIXELS = 4000000; // rows copied at a time when reading a large photo into WebAssembly memory

function makeCanvas(width, height) {
  if (typeof OffscreenCanvas === 'function') return new OffscreenCanvas(width, height);
  const canvas = document.createElement('canvas'); canvas.width = width; canvas.height = height; return canvas;
}
function release(canvas) { canvas.width = 1; canvas.height = 1; } // Safari frees canvas memory only when shrunk
function draw(target, source, sx, sy, sw, sh, width, height) {
  const context = target.getContext('2d');
  if (!context) throw Error('這個瀏覽器無法處理這麼大的照片');
  context.imageSmoothingEnabled = true; context.imageSmoothingQuality = 'high';
  context.drawImage(source, sx, sy, sw, sh, 0, 0, width, height);
  return context;
}
function toBlobNative(canvas, quality) {
  const made = canvas.convertToBlob ? canvas.convertToBlob({ type: 'image/webp', quality }).catch(() => null)
    : new Promise(resolve => canvas.toBlob(resolve, 'image/webp', quality));
  return made.then(b => b && b.type === 'image/webp' ? stripProfile(b) : null);
}

// Chrome/Edge embed an sRGB ICC profile; Pillow writes none. Drop it so the file carries image data only
// (the server rejects ICC/EXIF/XMP chunks). Without alpha the extended header is dropped as well.
async function stripProfile(blob) {
  const bytes = new Uint8Array(await blob.arrayBuffer()), view = new DataView(bytes.buffer), parts = [];
  let offset = 12, extended = null;
  while (offset + 8 <= bytes.length) {
    const type = String.fromCharCode(...bytes.subarray(offset, offset + 4)), size = view.getUint32(offset + 4, true), end = offset + 8 + size + (size & 1);
    if (type === 'VP8X') extended = bytes.slice(offset, end);
    else if (type !== 'ICCP') parts.push(bytes.subarray(offset, end));
    offset = end;
  }
  if (extended) { extended[8] &= ~0x20; if (extended[8]) parts.unshift(extended); }
  const length = parts.reduce((n, p) => n + p.length, 4), out = new Uint8Array(length + 8), outView = new DataView(out.buffer);
  out.set(bytes.subarray(0, 12)); outView.setUint32(4, length, true);
  let at = 12; for (const part of parts) { out.set(part, at); at += part.length; }
  return new Blob([out], { type: 'image/webp' });
}

async function nativeWebp() {
  try { const canvas = makeCanvas(2, 2); canvas.getContext('2d').fillRect(0, 0, 2, 2); return !!(await toBlobNative(canvas, 0.8)); } catch { return false; }
}

let wasmEncode = null;
async function loadWasm() {
  if (!wasmEncode) wasmEncode = import('/wedding/assets/vendor/webp/encode.js').then(async m => { await m.init(); return m.default; });
  wasmEncode.catch(() => { wasmEncode = null; });
  return wasmEncode;
}
async function toBlobWasm(imageData, quality) {
  const encode = await loadWasm();
  const buffer = await encode(imageData, { quality: Math.round(quality * 100), method: 4 });
  return new Blob([buffer], { type: 'image/webp' });
}
function pixels(canvas) { return canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height); }
// Reads the full-size photo a few rows at a time, so no canvas exceeds Safari's size limit.
function fullPixels(source, width, height) {
  const rows = Math.max(1, Math.min(height, Math.floor(STRIP_PIXELS / width)));
  const data = new Uint8ClampedArray(width * height * 4), strip = makeCanvas(width, rows);
  try {
    for (let y = 0; y < height; y += rows) {
      const h = Math.min(rows, height - y);
      const context = draw(strip, source, 0, y, width, h, width, h);
      data.set(context.getImageData(0, 0, width, h).data, y * width * 4);
      context.clearRect(0, 0, width, rows);
    }
  } finally { release(strip); }
  return new ImageData(data, width, height);
}

async function decode(file) {
  try {
    const bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    return { source: bitmap, width: bitmap.width, height: bitmap.height, close: () => bitmap.close() };
  } catch {
    // Older Safari: an <img> applies EXIF orientation as well.
    const url = URL.createObjectURL(file), image = new Image();
    image.decoding = 'async'; image.src = url;
    try { await image.decode(); } catch { URL.revokeObjectURL(url); throw Error('照片無法讀取，請確認是 JPG、PNG 或 WebP'); }
    return { source: image, width: image.naturalWidth, height: image.naturalHeight, close: () => { image.src = ''; URL.revokeObjectURL(url); } };
  }
}

// Halving levels: full size, 1/2, 1/4 ... Each size is made from the smallest level still at least 1.5x larger.
function scaledFrom(levels, edge) {
  const full = levels[0], scale = Math.min(1, edge / Math.max(full.width, full.height));
  const width = Math.max(1, Math.round(full.width * scale)), height = Math.max(1, Math.round(full.height * scale));
  while (true) {
    const last = levels[levels.length - 1], nw = Math.round(last.width / 2), nh = Math.round(last.height / 2);
    if (nw < width * 1.5 || nh < 1) break;
    const canvas = makeCanvas(nw, nh); draw(canvas, last.source, 0, 0, last.width, last.height, nw, nh);
    levels.push({ source: canvas, width: nw, height: nh, own: true });
  }
  let from = levels[0];
  for (const level of levels) if (level.width >= width * 1.5) from = level;
  const canvas = makeCanvas(width, height); draw(canvas, from.source, 0, 0, from.width, from.height, width, height);
  return canvas;
}

export async function createEncoder() {
  const native = await nativeWebp();
  if (!native) await loadWasm(); // fail early with a clear message if the encoder cannot load
  async function encode(canvas, quality) {
    if (native) { const blob = await toBlobNative(canvas, quality); if (blob) return blob; }
    return toBlobWasm(pixels(canvas), quality);
  }
  async function preview(photo, quality) {
    if (native && photo.width * photo.height <= 50000000) {
      let canvas = null;
      try {
        canvas = makeCanvas(photo.width, photo.height); draw(canvas, photo.source, 0, 0, photo.width, photo.height, photo.width, photo.height);
        const blob = await toBlobNative(canvas, quality); if (blob) return blob;
      } catch { /* canvas too large for this device: use WebAssembly */ } finally { if (canvas) release(canvas); }
    }
    return toBlobWasm(fullPixels(photo.source, photo.width, photo.height), quality);
  }
  return {
    native,
    // onStep(text) reports progress; returns WebP blobs and the upright size.
    async process(file, onStep = () => {}) {
      const photo = await decode(file), levels = [{ source: photo.source, width: photo.width, height: photo.height }], out = { width: photo.width, height: photo.height };
      try {
        for (const kind of ['thumbnail', 'medium']) {
          const [edge, quality] = SPECS[kind], canvas = scaledFrom(levels, edge);
          try { out[kind] = await encode(canvas, quality); } finally { release(canvas); }
          onStep(kind);
        }
        for (const level of levels) if (level.own) release(level.source);
        levels.length = 1;
        out.preview = await preview(photo, PREVIEW_QUALITY);
        onStep('preview');
        return out;
      } finally {
        for (const level of levels) if (level.own) release(level.source);
        photo.close();
      }
    },
  };
}

// GA47: desktops process several photos at once in background threads (Web Workers), one per four CPU cores,
// at most four. Phones and tablets keep one photo at a time on the page itself to stay within their memory.
function isDesktop() {
  const agent = navigator.userAgent || '';
  if (navigator.userAgentData && navigator.userAgentData.mobile) return false;
  return !/Android|iPhone|iPad|iPod|Mobile/i.test(agent) && !(/Macintosh/.test(agent) && navigator.maxTouchPoints > 1);
}
function workerPool(size) {
  return new Promise((resolve, reject) => {
    const workers = [], waiting = [], jobs = new Map(); let seq = 0, started = 0, failed = false;
    const fail = error => { if (failed) return; failed = true; workers.forEach(w => w.terminate()); reject(error); };
    const take = worker => { const job = waiting.shift(); if (!job) { worker.idle = true; return; } worker.idle = false; jobs.set(job.id, job); job.worker = worker; worker.postMessage({ id: job.id, file: job.file }); };
    for (let i = 0; i < size; i++) {
      let worker;
      try { worker = new Worker('/wedding/assets/js/gallery-encode-worker.js', { type: 'module' }); } catch (error) { fail(error); return; }
      worker.idle = false; workers.push(worker);
      worker.onerror = event => { event.preventDefault(); if (started < size) fail(Error('背景處理無法啟動')); else for (const [id, job] of jobs) if (job.worker === worker) { jobs.delete(id); job.reject(Error('照片處理失敗')); take(worker); } };
      worker.onmessage = ({ data }) => {
        if ('ready' in data) {
          if (!data.ready) { fail(Error(data.error)); return; }
          started++; take(worker);
          if (started === size) resolve({ native: true, size, process: file => new Promise((res, rej) => { const job = { id: ++seq, file, resolve: res, reject: rej }; waiting.push(job); const idle = workers.find(w => w.idle); if (idle) take(idle); }) });
          return;
        }
        const job = jobs.get(data.id); if (!job) return; jobs.delete(data.id);
        if (data.error) job.reject(Error(data.error)); else job.resolve(data.out);
        take(worker);
      };
    }
  });
}
export async function createProcessor() {
  const size = isDesktop() && typeof Worker === 'function' ? Math.max(1, Math.min(4, Math.floor((navigator.hardwareConcurrency || 4) / 4))) : 1;
  if (size > 1) { try { return await workerPool(size); } catch { /* fall back to one photo at a time on the page */ } }
  const encoder = await createEncoder();
  return { native: encoder.native, size: 1, process: file => encoder.process(file) };
}

export async function sha256(file) {
  if (!globalThis.crypto?.subtle) return null;
  return [...new Uint8Array(await crypto.subtle.digest('SHA-256', await file.arrayBuffer()))].map(b => b.toString(16).padStart(2, '0')).join('');
}
