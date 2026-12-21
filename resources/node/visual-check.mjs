// Kontrola wyglądu strony: zrzut górnej części strony (1366 × do 2400 px) i porównanie z zapisanym wzorem.
// Użycie: node resources/node/visual-check.mjs <ścieżka do Chrome> <adres> <plik wyjściowy PNG> [<plik wzoru PNG>]
// Wynik: JSON { ok, diff (odsetek zmienionego obrazu 0–100 albo null bez wzoru), height, html (początek kodu – do rozpoznania ekranu weryfikacji) }.
// Ekranów weryfikacji zabezpieczeń nie obchodzimy – rozpoznaje je strona PHP i taki zrzut nie jest porównywany.
import { readFileSync, writeFileSync } from 'node:fs';
import puppeteer from 'puppeteer-core';

const [executablePath, url, outFile, baseFile] = process.argv.slice(2);
const WIDTH = 1366;
const MAX_HEIGHT = 2400;
const out = { ok: false, diff: null, height: null, html: null, error: null };
let browser;
try {
    browser = await puppeteer.launch({
        executablePath,
        headless: true,
        args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu', '--lang=pl-PL', `--window-size=${WIDTH},900`, '--hide-scrollbars'],
    });
    const page = await browser.newPage();
    await page.setViewport({ width: WIDTH, height: 900 });
    await page.setExtraHTTPHeaders({ 'Accept-Language': 'pl-PL,pl;q=0.9,en;q=0.8' });
    await page.emulateMediaFeatures([{ name: 'prefers-reduced-motion', value: 'reduce' }]);
    const response = await page.goto(url, { waitUntil: 'domcontentloaded', timeout: 30000 });
    out.status = response?.status() ?? null;
    await new Promise((r) => setTimeout(r, 2000));
    // przewinięcie w dół i z powrotem – obrazy ładowane „leniwie” zdążą się pojawić
    await page.evaluate(async (max) => {
        for (let y = 0; y < Math.min(document.body.scrollHeight, max); y += 600) {
            window.scrollTo(0, y);
            await new Promise((r) => setTimeout(r, 120));
        }
        window.scrollTo(0, 0);
    }, MAX_HEIGHT);
    // animacje, karuzele i filmy dają różny obraz przy każdym wejściu – zatrzymujemy je przed zrzutem
    await page.addStyleTag({ content: '*,*::before,*::after{animation:none!important;transition:none!important;caret-color:transparent!important;scroll-behavior:auto!important}video,iframe{visibility:hidden!important}' });
    await new Promise((r) => setTimeout(r, 1200));
    out.html = (await page.evaluate(() => document.documentElement.outerHTML)).slice(0, 200000);
    const pageHeight = await page.evaluate(() => Math.max(document.documentElement.scrollHeight, document.body?.scrollHeight ?? 0));
    out.height = Math.max(200, Math.min(pageHeight, MAX_HEIGHT));
    const shot = await page.screenshot({ type: 'png', clip: { x: 0, y: 0, width: WIDTH, height: out.height }, captureBeyondViewport: true });
    writeFileSync(outFile, shot);
    await page.close();

    if (baseFile) {
        const cmp = await browser.newPage();
        const a = 'data:image/png;base64,' + readFileSync(baseFile).toString('base64');
        const b = 'data:image/png;base64,' + Buffer.from(shot).toString('base64');
        out.diff = await cmp.evaluate(async (a, b) => {
            const load = (src) => new Promise((res, rej) => { const i = new Image(); i.onload = () => res(i); i.onerror = rej; i.src = src; });
            const [ia, ib] = await Promise.all([load(a), load(b)]);
            const scale = 0.25; // porównujemy pomniejszone obrazy – drobne przesunięcia czcionek nie liczą się jako zmiana
            const w = Math.round(Math.max(ia.width, ib.width) * scale);
            const h = Math.round(Math.max(ia.height, ib.height) * scale);
            const data = (img) => {
                const c = document.createElement('canvas');
                c.width = w; c.height = h;
                const x = c.getContext('2d', { willReadFrequently: true });
                x.fillStyle = '#ff00ff'; // obszar, którego w jednym ze zrzutów nie ma (inna wysokość strony), liczy się jako zmieniony
                x.fillRect(0, 0, w, h);
                x.drawImage(img, 0, 0, Math.round(img.width * scale), Math.round(img.height * scale));
                return x.getImageData(0, 0, w, h).data;
            };
            const da = data(ia), db = data(ib);
            let changed = 0;
            for (let i = 0; i < da.length; i += 4) {
                if (Math.abs(da[i] - db[i]) > 32 || Math.abs(da[i + 1] - db[i + 1]) > 32 || Math.abs(da[i + 2] - db[i + 2]) > 32) changed++;
            }
            return Math.round((changed / (w * h)) * 10000) / 100;
        }, a, b);
        await cmp.close();
    }
    out.ok = true;
} catch (e) {
    out.error = String(e?.message ?? e).slice(0, 250);
} finally {
    await browser?.close().catch(() => {});
}
process.stdout.write(JSON.stringify(out));
