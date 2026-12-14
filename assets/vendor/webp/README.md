# WebP 編碼器（GA46）

家庭相簿管理頁在不能用畫布輸出 WebP 的瀏覽器（例如 iPhone、iPad 的 Safari）上傳照片時，用這裡的 WebAssembly 版 libwebp 產生預覽與縮圖。

- `@jsquash/webp` 1.5.0（Apache-2.0，libwebp 編碼器）：encode.js、meta.js、utils.js、codec/enc/*
- `wasm-feature-detect` 1.10.1（Apache-2.0）：wasm-feature-detect.js（原 dist/esm/index.js）
- 唯一修改：encode.js 的 `import { simd } from 'wasm-feature-detect'` 改為相對路徑 `./wasm-feature-detect.js`，瀏覽器才能直接載入。
- 來源：npm registry（registry.npmjs.org），2026-12-14 下載。
