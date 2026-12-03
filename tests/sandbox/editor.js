// FreeScout's reply editor in headless Chromium, logged in as the sandbox agent. Used by
// formatting.sh to check that HTML written by the connector is what the editor writes and keeps.
//
//   node editor.js type <conversation id>             types a formatted reply and saves it as a draft
//   node editor.js reopen <conversation id> <draft id> opens a draft with Edit and saves it unchanged
//
// Prints the body the editor posted with each save_draft, one JSON string per line ("POSTED ...").
// Needs Playwright with Chromium: set PLAYWRIGHT_MODULE to its path when it is not installed where
// Node finds it (e.g. PLAYWRIGHT_MODULE=/path/to/node_modules/playwright).
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');
const [mode, conversation, draft] = process.argv.slice(2);
const BASE = process.env.FREESCOUT_SANDBOX_URL;
const EDITOR = '.conv-reply-block .note-editable';

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage();
  const posted = [];
  page.on('request', (request) => {
    if (request.url().includes('/conversation/ajax') && request.method() === 'POST') {
      const params = new URLSearchParams(request.postData() || '');
      if (params.get('action') === 'save_draft') {
        posted.push(params.get('body'));
      }
    }
  });

  await page.goto(BASE + '/login');
  await page.fill('input[name=email]', process.env.FREESCOUT_SANDBOX_AGENT_EMAIL);
  await page.fill('input[name=password]', process.env.FREESCOUT_SANDBOX_AGENT_PASSWORD);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  await page.goto(BASE + '/conversation/' + conversation);
  // The editor's own commands, as its toolbar buttons call them.
  const command = (name, value) => page.evaluate(([name, value]) => $('#body').summernote(name, value), [name, value]);

  if (mode === 'type') {
    await page.click('.conv-reply:visible');
    await page.waitForSelector(EDITOR, { state: 'visible' });
    await page.click(EDITOR);
    const keys = page.keyboard;
    await keys.type('Hello Ana,'); await keys.press('Enter'); await keys.press('Enter');
    await keys.type('First line'); await keys.press('Shift+Enter'); await keys.type('second line'); await keys.press('Enter');
    await keys.type('Plain '); await keys.press('Control+b'); await keys.type('bold'); await keys.press('Control+b');
    await keys.type(' and '); await keys.press('Control+i'); await keys.type('italic'); await keys.press('Control+i');
    await keys.type(' & <tag> "q"'); await keys.press('Enter');
    await command('insertUnorderedList');
    await keys.type('item one'); await keys.press('Enter'); await keys.type('item two');
    await keys.press('Enter'); await command('insertUnorderedList');
    await keys.type('See ');
    // The link dialog does not take typed input in headless Chromium: its own command instead,
    // with "Open in new window" ticked, as the dialog has it by default.
    await command('createLink', { text: 'our site', url: 'https://example.com/a?b=1&c=2', isNewWindow: true });
  } else if (mode === 'reopen') {
    await page.click('.thread[data-thread_id="' + draft + '"] .edit-draft-trigger');
    await page.waitForSelector(EDITOR, { state: 'visible' });
    await page.waitForTimeout(500);
  } else {
    throw new Error('Unknown mode: ' + mode);
  }

  await page.click('.conv-reply-block .note-btn-save-draft');
  await page.waitForResponse((response) => response.url().includes('/conversation/ajax'));
  await page.waitForTimeout(500);
  for (const body of posted) {
    console.log('POSTED ' + JSON.stringify(body));
  }
  await browser.close();
})().catch((error) => {
  console.error(error.message || error);
  process.exit(1);
});
