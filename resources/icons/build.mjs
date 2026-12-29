// アプリのアイコンの PNG と favicon.ico を、同じディレクトリの SVG から作る（ExecPlan 027 U1）。使い方は README.md。
import { readFile, writeFile } from 'node:fs/promises';
import { chromium } from 'playwright';

const publicDirectory = new URL('../../public/', import.meta.url);

const ICONS = [
    { file: 'app-icons/icon-192.png', source: 'icon.svg', size: 192, opaque: false },
    { file: 'app-icons/icon-512.png', source: 'icon.svg', size: 512, opaque: false },
    { file: 'app-icons/icon-maskable-512.png', source: 'icon-full.svg', size: 512, opaque: true },
    { file: 'app-icons/apple-touch-icon.png', source: 'icon-full.svg', size: 180, opaque: true },
];
const FAVICON_SIZES = [16, 32, 48];

const browser = await chromium.launch();

async function render(source, size, opaque) {
    const svg = await readFile(new URL(source, import.meta.url), 'utf8');
    const page = await browser.newPage({ viewport: { width: size, height: size } });
    await page.setContent(`<style>body { margin: 0 } svg { display: block; width: 100vw; height: 100vh }</style>${svg}`);
    const png = await page.screenshot({ omitBackground: !opaque });
    await page.close();

    return png;
}

/** PNG をそのまま入れた ICO（先頭に件数、続けて1件16バイトの目次、その後ろに画像） */
function ico(images) {
    const header = Buffer.alloc(6 + 16 * images.length);
    header.writeUInt16LE(1, 2);
    header.writeUInt16LE(images.length, 4);
    let offset = header.length;
    images.forEach(({ size, png }, index) => {
        const entry = 6 + 16 * index;
        header.writeUInt8(size, entry);
        header.writeUInt8(size, entry + 1);
        header.writeUInt16LE(1, entry + 4);
        header.writeUInt16LE(32, entry + 6);
        header.writeUInt32LE(png.length, entry + 8);
        header.writeUInt32LE(offset, entry + 12);
        offset += png.length;
    });

    return Buffer.concat([header, ...images.map(({ png }) => png)]);
}

try {
    for (const { file, source, size, opaque } of ICONS) {
        await writeFile(new URL(file, publicDirectory), await render(source, size, opaque));
    }

    const images = [];
    for (const size of FAVICON_SIZES) {
        images.push({ size, png: await render('icon.svg', size, false) });
    }
    await writeFile(new URL('favicon.ico', publicDirectory), ico(images));
} finally {
    await browser.close();
}
