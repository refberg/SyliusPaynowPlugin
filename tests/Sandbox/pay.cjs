// Pays a Paynow sandbox payment the way a customer would: BLIK with a test code
// (111111 confirms, 444444 ends in ERROR after about 20 s; see the Paynow sandbox documentation).
// Usage: node tests/Sandbox/pay.cjs <redirectUrl> [blikCode]
// Requires Playwright with Chromium (npm install playwright && npx playwright install chromium);
// set CHROME_CDP_URL to use a running Chrome instead.
const { chromium } = require('playwright');

(async () => {
    const [url, code = '111111'] = process.argv.slice(2);
    if (!url || !url.startsWith('https://paywall.sandbox.paynow.pl/')) {
        throw new Error('Only Paynow sandbox paywall pages are allowed.');
    }

    const cdpUrl = process.env.CHROME_CDP_URL;
    const browser = cdpUrl ? await chromium.connectOverCDP(cdpUrl) : await chromium.launch();
    const context = await browser.newContext({ locale: 'en-US' });
    try {
        const page = await context.newPage();
        await page.goto(url, { waitUntil: 'networkidle', timeout: 60000 });
        await page.locator('#blik-input').pressSequentially(code);
        await page.locator('button:has-text("PŁACĘ"), button:has-text("PAY")').first().click();
        // Paynow redirects to continueUrl afterwards; the shop is not reachable from here, which is fine.
        await page.waitForTimeout(5000);
    } finally {
        await context.close();
        if (!cdpUrl) {
            await browser.close();
        }
    }
    process.exit(0);
})().catch((error) => {
    console.error(error.message);
    process.exit(1);
});
