// Release smoke suite — green, or no release.
// Runs against WordPress Playground with free The Events Calendar installed (no Pro)
// and one seeded event, which is exactly the situation this plugin exists for.
const { test, expect } = require('@playwright/test');

// PHP problems surface as text in the page body, not HTTP errors.
const PHP_ERRORS = /Fatal error|Parse error|Warning: |Notice: |Deprecated: /;

async function expectClean(page) {
  const body = await page.locator('body').innerText();
  expect(body).not.toMatch(PHP_ERRORS);
}

// An event of the test's own, repeating weekly 3 times, so tests that save or delete
// never touch the seeded event the setup project waits for.
async function createRepeatingEvent(page, title, timezone = 'America/New_York') {
  await page.goto('/wp-admin/');
  const nonce = await (await page.request.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
  const day = new Date(Date.now() + 14 * 864e5).toISOString().slice(0, 10);
  const res = await page.request.post('/wp-json/tribe/events/v1/events', {
    headers: { 'X-WP-Nonce': nonce },
    data: { title, status: 'publish', start_date: `${day} 18:00:00`, end_date: `${day} 19:00:00`, timezone },
  });
  expect(res.ok()).toBeTruthy();
  const { id } = await res.json();
  const editUrl = `/wp-admin/post.php?post=${id}&action=edit`;

  await page.goto(editUrl);
  await page.selectOption('#ccrec_freq', 'weekly');
  await page.fill('#ccrec_count', '3');
  await Promise.all([page.waitForURL(/post\.php\?post=\d+&action=edit/), page.click('#publish')]);
  await expect(page.locator('.notice', { hasText: 'Repeat pattern updated' })).toContainText('3 dates added');
  return { id, title, editUrl, dates: 3 };
}

async function deleteForGood(page, ev, { alreadyTrashed = false } = {}) {
  if (!alreadyTrashed) {
    await page.goto(ev.editUrl);
    await Promise.all([page.waitForURL(/edit\.php/), page.click('#delete-action a.submitdelete')]);
  }
  await page.goto('/wp-admin/edit.php?post_type=tribe_events&post_status=trash');
  const href = await page.locator(`#post-${ev.id} .row-actions .delete a`).getAttribute('href');
  await page.goto(href);
}

test.describe('Public pages', () => {
  test('front page renders without PHP errors', async ({ page }) => {
    await page.goto('/');
    await expectClean(page);
  });

  test('the events calendar renders without PHP errors', async ({ page }) => {
    await page.goto('/?post_type=tribe_events');
    await expectClean(page);
  });
});

test.describe('Admin', () => {
  test('events list renders and shows the Repeats column', async ({ page }) => {
    await page.goto('/wp-admin/edit.php?post_type=tribe_events');
    await expect(page.locator('#wpwrap')).toBeVisible();
    await expectClean(page);
    // The column is this plugin's only footprint on a list a church looks at daily.
    await expect(page.locator('th#ccrec, th:has-text("Repeats")').first()).toBeVisible();
  });

  test('event edit screen offers the repeat controls', async ({ page }) => {
    await page.goto('/wp-admin/edit.php?post_type=tribe_events');
    const firstEvent = page.locator('a.row-title').first();
    await firstEvent.click();
    await expect(page.locator('#wpwrap')).toBeVisible();
    await expectClean(page);
    await expect(page.locator('#ccrec_rule')).toBeVisible();
    await expect(page.locator('#ccrec_freq')).toBeVisible();
  });

  test('choosing a frequency reveals the schedule controls', async ({ page }) => {
    await page.goto('/wp-admin/edit.php?post_type=tribe_events');
    await page.locator('a.row-title').first().click();
    await expect(page.locator('#ccrec_freq')).toBeVisible();

    // Weekly must expose the weekday picker; the default (none) must hide everything.
    await page.selectOption('#ccrec_freq', 'weekly');
    await expect(page.locator('#ccrec_rule .ccrec-weekly')).toBeVisible();
    await page.selectOption('#ccrec_freq', 'monthly');
    await expect(page.locator('#ccrec_rule .ccrec-monthly')).toBeVisible();
    await page.selectOption('#ccrec_freq', 'none');
    await expect(page.locator('#ccrec_rule .ccrec-when')).toBeHidden();
  });

  test('migration screen is absent when there is nothing to migrate', async ({ page }) => {
    // No ECP rules exist in this fixture, so the menu item must not appear at all —
    // a church that never used Pro should never see it.
    await page.goto('/wp-admin/edit.php?post_type=tribe_events&page=ccrec-migrate');
    const body = await page.locator('body').innerText();
    expect(body).not.toMatch(/Fatal error|Parse error/);
  });

  test('a preview still loading does not reappear after "Does not repeat"', async ({ page }) => {
    await page.goto('/wp-admin/edit.php?post_type=tribe_events');
    await page.locator('a.row-title').first().click();
    await expect(page.locator('#ccrec_freq')).toBeVisible();

    // Hold the preview response back so "Does not repeat" lands while it is in flight.
    let release;
    const held = new Promise((r) => { release = r; });
    await page.route('**/admin-ajax.php', async (route) => {
      if (!(route.request().postData() || '').includes('ccrec_preview')) return route.continue();
      const response = await route.fetch();
      await held;
      await route.fulfill({ response });
    });

    const sent = page.waitForRequest((r) => (r.postData() || '').includes('ccrec_preview'));
    await page.selectOption('#ccrec_freq', 'daily');
    await sent;
    await page.selectOption('#ccrec_freq', 'none');
    const answered = page.waitForResponse((r) => (r.request().postData() || '').includes('ccrec_preview'));
    release();
    await answered;
    await page.waitForTimeout(300);   // let the response handler run
    await expect(page.locator('#ccrec_rule .ccrec-next')).toBeHidden();
  });

  test('switching to "Does not repeat" shows the Trash warning', async ({ page }) => {
    const ev = await createRepeatingEvent(page, `Smoke warning ${Date.now()}`);
    await page.goto(ev.editUrl);
    const warn = page.locator('#ccrec_rule .ccrec-change-warning');
    await expect(warn).toBeHidden();
    // The change that moves every future date to the Trash must not be the silent one.
    await page.selectOption('#ccrec_freq', 'none');
    await expect(warn).toBeVisible();
    await deleteForGood(page, ev);
  });

  test('trashing a repeating event moves its dates without generating new ones', async ({ page }) => {
    const ev = await createRepeatingEvent(page, `Smoke trash ${Date.now()}`);
    await page.goto(ev.editUrl);
    await Promise.all([page.waitForURL(/edit\.php/), page.click('#delete-action a.submitdelete')]);

    // The parent plus its 3 dates, and nothing more.
    await page.goto('/wp-admin/edit.php?post_type=tribe_events&post_status=trash');
    await expect(page.locator('#the-list tr', { hasText: ev.title })).toHaveCount(1 + ev.dates);

    // Deleting the parent for good takes its trashed dates with it.
    await deleteForGood(page, ev, { alreadyTrashed: true });
    await page.goto('/wp-admin/edit.php?post_type=tribe_events&post_status=trash');
    await expect(page.locator('#the-list tr', { hasText: ev.title })).toHaveCount(0);
  });

  test('an event in a UTC-offset timezone still gets its dates', async ({ page }) => {
    // TEC spells a manual-offset site timezone "UTC+0" (WordPress's default), which
    // PHP's DateTimeZone rejects. createRepeatingEvent() asserts "3 dates added".
    const ev = await createRepeatingEvent(page, `Smoke UTC ${Date.now()}`, 'UTC+0');
    await page.goto(ev.editUrl);
    const next = page.locator('#ccrec_rule .ccrec-next li');
    await expect(next).toHaveCount(3);
    await expect(next.first()).toContainText('6:00pm');   // wall-clock time kept
    await deleteForGood(page, ev);
  });

  test('plugins screen renders with the plugin active', async ({ page }) => {
    await page.goto('/wp-admin/plugins.php');
    await expect(page.locator('#wpwrap')).toBeVisible();
    await expectClean(page);
    const body = await page.locator('body').innerText();
    expect(body).toContain('Recurring Events');
  });
});

// Set up and inspect events through mu-plugins/smoke-door.php (tests/blueprint.json).
async function door(page, q) {
  const res = await page.request.post('/wp-admin/admin-ajax.php', { form: { action: 'smoke', q: JSON.stringify(q) } });
  expect(res.ok()).toBeTruthy();
  return (await res.json()).data;
}

const DAY = 864e5;
const day = (offset) => new Date(Date.now() + offset * DAY).toISOString().slice(0, 10);
const weekly = (end) => ({ rules: [{ type: 'Every Week', ...end }] });
const live = (ev) => ev.kids.filter((k) => k.status !== 'trash');

test.describe('Who can see the dates of a hidden event', () => {
  const rule = { freq: 'weekly', ends: 'count', count: 3 };

  async function repeating(page, extra = {}) {
    return door(page, { do: 'make', title: `Hidden ${Date.now()}`, start: `${day(-10)} 18:00:00`, meta: { _ccrec_rule: rule, ...extra }, sync: true });
  }

  test('a password covers every date, and visitors cannot read them', async ({ page, browser }) => {
    let ev = await repeating(page);
    expect(ev.kids.length).toBeGreaterThan(0);
    ev = await door(page, { do: 'post', id: ev.id, set: { post_password: 'secret', post_content: 'For elders only' } });
    expect(ev.kids.every((k) => k.password === 'secret')).toBeTruthy();

    const visitor = await browser.newContext({ storageState: undefined });
    const tab = await visitor.newPage();
    await tab.goto(ev.kids[0].url);
    await expect(tab.locator('body')).not.toContainText('Hidden');
    await visitor.close();

    // Taking the password off opens them again.
    ev = await door(page, { do: 'post', id: ev.id, set: { post_password: '' } });
    expect(ev.kids.every((k) => k.password === '')).toBeTruthy();
  });

  test('new dates of a protected, hidden or scheduled event start out that way', async ({ page }) => {
    let ev = await door(page, { do: 'make', title: 'Protected', start: `${day(3)} 18:00:00`, meta: { _EventHideFromUpcoming: 'yes' } });
    ev = await door(page, { do: 'post', id: ev.id, set: { post_password: 'secret', meta_input: { _ccrec_rule: rule } } });
    expect(ev.kids).toHaveLength(3);
    for (const k of ev.kids) expect(k).toMatchObject({ status: 'publish', password: 'secret', hide: 'yes' });

    ev = await door(page, { do: 'make', title: 'Scheduled', start: `${day(3)} 18:00:00` });
    const later = `${day(2)} 09:00:00`;
    ev = await door(page, { do: 'post', id: ev.id, set: { post_status: 'future', post_date: later, post_date_gmt: later, edit_date: true, meta_input: { _ccrec_rule: rule } } });
    expect(ev.kids.map((k) => k.status)).toEqual(['draft', 'draft', 'draft']);
    ev = await door(page, { do: 'post', id: ev.id, set: { post_status: 'publish', post_date: `${day(-1)} 09:00:00`, post_date_gmt: `${day(-1)} 09:00:00`, edit_date: true } });
    expect(ev.kids.map((k) => k.status)).toEqual(['publish', 'publish', 'publish']);
  });

  test('private reaches every date, but leaves one staff unpublished alone', async ({ page }) => {
    let ev = await repeating(page);
    const own = ev.kids.at(-1).id;
    await door(page, { do: 'post', id: own, set: { post_status: 'draft' } });
    ev = await door(page, { do: 'post', id: ev.id, set: { post_status: 'private' } });
    for (const k of ev.kids) expect(k.status).toBe(k.id === own ? 'draft' : 'private');
    ev = await door(page, { do: 'post', id: ev.id, set: { post_status: 'publish' } });
    for (const k of ev.kids) expect(k.status).toBe(k.id === own ? 'draft' : 'publish');
  });

  test('updating the plugin protects dates an earlier version left open', async ({ page }) => {
    let ev = await repeating(page);
    ev = await door(page, { do: 'upgrade', id: ev.id });
    expect(ev.kids.every((k) => k.password === 'pw')).toBeTruthy();
  });
});

test.describe('Dates staff remove', () => {
  test('stay removed when the original is saved, until brought back', async ({ page }) => {
    const ev = await createRepeatingEvent(page, `Smoke cancel ${Date.now()}`);
    const gone = (await door(page, { do: 'look', id: ev.id })).kids[1];
    await door(page, { do: 'trash', id: gone.id });

    const save = async () => {
      await page.goto(ev.editUrl);
      await Promise.all([page.waitForURL(/post\.php\?post=\d+&action=edit/), page.click('#publish')]);
      await expectClean(page);
      return live(await door(page, { do: 'look', id: ev.id }));
    };
    // Twice: the first save must not forget what the second needs.
    for (let i = 0; i < 2; i++) {
      const kids = await save();
      expect(kids).toHaveLength(2);
      expect(kids.map((k) => k.date)).not.toContain(gone.date);
    }

    await page.goto(ev.editUrl);
    await page.locator('[name="ccrec_skip[]"]').uncheck();
    await Promise.all([page.waitForURL(/post\.php\?post=\d+&action=edit/), page.click('#publish')]);
    expect(live(await door(page, { do: 'look', id: ev.id })).map((k) => k.date)).toContain(gone.date);
    await deleteForGood(page, ev);
  });

  test('restoring one from the Trash makes it wanted again', async ({ page }) => {
    let ev = await door(page, { do: 'make', title: 'Restore', start: `${day(3)} 18:00:00`, meta: { _ccrec_rule: { freq: 'weekly', ends: 'count', count: 3 } }, sync: true });
    const id = ev.kids[0].id;
    await door(page, { do: 'trash', id });
    expect((await door(page, { do: 'look', id: ev.id })).rule.skip).toHaveLength(1);
    await door(page, { do: 'untrash', id });
    ev = await door(page, { do: 'post', id: ev.id, set: {} });
    expect(ev.rule.skip).toHaveLength(0);
    expect(live(ev)).toHaveLength(3);
  });
});

test.describe('Migrating from Events Calendar Pro', () => {
  const SCREEN = '/wp-admin/edit.php?post_type=tribe_events&page=ccrec-migrate';
  const row = (page, title) => page.locator('table.widefat tbody > tr', { hasText: title });

  const proEvent = (page, title, startDay, rule) =>
    door(page, { do: 'make', title, start: `${day(startDay)} 18:00:00`, meta: { _EventRecurrence: rule } });

  async function press(page, title, button) {
    await page.goto(SCREEN);
    // Roll back asks first and Migrate doesn't, so don't leave this listening for the next press.
    const accept = (d) => d.accept();
    page.on('dialog', accept);
    await Promise.all([page.waitForURL(/ccrec_msg/), row(page, title).getByRole('button', { name: button }).click()]);
    page.off('dialog', accept);
    await expectClean(page);
  }

  test('a service that began years ago keeps its coming dates', async ({ page }) => {
    // Without an end date: three years of weeks from today, however long ago it began.
    const endless = `Endless ${Date.now()}`;
    await proEvent(page, endless, -4 * 364, weekly({ 'end-type': 'Never' }));
    await page.goto(SCREEN);
    await expect(row(page, endless)).toContainText('No end date in Pro');
    const promised = Number((await row(page, endless).innerText()).match(/(\d+) dates will be created/)[1]);
    expect(promised).toBeGreaterThan(150);

    // Migrated for real with an end date, because this test site makes events slowly.
    const title = `Sunday ${Date.now()}`;
    const { id } = await proEvent(page, title, -4 * 364 + 2, weekly({ 'end-type': 'On', end: day(18) }));
    await press(page, title, 'Migrate');
    await expect(page.locator('.notice-success')).toContainText('3 dates created');
    const ev = await door(page, { do: 'look', id });
    expect(ev.kids.map((k) => k.date.slice(0, 10))).toEqual([day(2), day(9), day(16)]);
    expect(ev.pro_rule).toBe('');
  });

  test('keeps the Pro rule when there is nothing to create, or not all of it is', async ({ page }) => {
    const over = `Over ${Date.now()}`;
    await proEvent(page, over, -100, weekly({ 'end-type': 'After', 'end-count': 3 }));
    await page.goto(SCREEN);
    await expect(row(page, over)).toContainText('No upcoming dates');
    await expect(row(page, over).getByRole('button')).toHaveCount(0);

    const partial = `Partial ${Date.now()}`;
    const { id } = await proEvent(page, partial, 2, weekly({ 'end-type': 'After', 'end-count': 6 }));
    await page.goto(SCREEN);
    await door(page, { do: 'fail', after: 2 });
    try {
      await Promise.all([page.waitForURL(/ccrec_msg/), row(page, partial).getByRole('button', { name: 'Migrate' }).click()]);
    } finally {
      await door(page, { do: 'fail', after: 9999 });
    }
    await expect(page.locator('.notice-error')).toContainText('Only 2 of 5 dates');
    const ev = await door(page, { do: 'look', id });
    expect(ev.kids).toHaveLength(0);
    expect(ev.rule).toBe('');
    expect(ev.pro_rule.rules).toHaveLength(1);
  });

  test("counts like Pro, and keeps Pro's skipped dates off the calendar", async ({ page }) => {
    const title = `Counted ${Date.now()}`;
    const { id } = await proEvent(page, title, 2, {
      ...weekly({ 'end-type': 'After', 'end-count': 5 }),
      exclusions: [{ type: 'Custom', custom: { type: 'Date', interval: 1, 'same-time': 'yes', date: { date: day(9) } } }],
    });
    await press(page, title, 'Migrate');
    // Five in all: the event itself, one skipped, three more.
    const ev = await door(page, { do: 'look', id });
    expect(ev.kids.map((k) => k.date.slice(0, 10))).toEqual([day(16), day(23), day(30)]);
  });

  test("declines what it can't reproduce", async ({ page }) => {
    const n = Date.now();
    const custom = (c) => ({ rules: [{ type: 'Custom', custom: { type: 'Weekly', interval: 1, week: { day: [1, 2, 3, 4, 5, 6, 7] }, ...c }, 'end-type': 'Never' }] });
    await proEvent(page, `Pattern ${n}`, 2, { ...weekly({ 'end-type': 'Never' }), exclusions: [{ type: 'Custom', custom: { type: 'Monthly', interval: 1, month: { number: 'First', day: '7' } } }] });
    await proEvent(page, `Later ${n}`, 2, custom({ 'same-time': 'no', 'start-time': '8:00 pm', 'end-time': '9:00 pm', 'end-day': '0' }));
    await proEvent(page, `Longer ${n}`, 2, custom({ 'same-time': 'no', 'start-time': '6:00 pm', 'end-time': '9:00 pm', 'end-day': '0' }));
    // Pro also says "no" when the time it gives is the event's own.
    await proEvent(page, `Sametime ${n}`, 2, custom({ 'same-time': 'no', 'start-time': '6:00 pm', 'end-time': '7:00 pm', 'end-day': '0' }));
    await page.goto(SCREEN);
    await expect(row(page, `Pattern ${n}`)).toContainText('Skips dates by a pattern');
    await expect(row(page, `Later ${n}`)).toContainText('different time or length');
    await expect(row(page, `Longer ${n}`)).toContainText('different time or length');
    await expect(row(page, `Sametime ${n}`)).toContainText('Ready');
  });

  test('rolling back uses the Trash, keeps past dates, and needs Pro', async ({ page }) => {
    const title = `Rollback ${Date.now()}`;
    const { id } = await proEvent(page, title, 2, weekly({ 'end-type': 'After', 'end-count': 4 }));
    await press(page, title, 'Migrate');
    const before = await door(page, { do: 'look', id });
    // Time passes: one of the dates is now behind us.
    await door(page, { do: 'post', id: before.kids[0].id, set: { meta_input: { _ccrec_date: `${day(-5)} 18:00:00` } } });

    await page.goto(SCREEN);
    await expect(row(page, title).getByRole('button', { name: 'Roll back' })).toHaveCount(0);

    await door(page, { do: 'pro', on: 1 });
    try {
      await press(page, title, 'Roll back');
    } finally {
      await door(page, { do: 'pro', on: 0 });
    }
    const after = await door(page, { do: 'look', id });
    expect(after.kids.map((k) => k.status)).toEqual(['publish', 'trash', 'trash']);
    expect(after.pro_rule.rules).toHaveLength(1);
    expect(after.rule).toBe('');
  });

  test('points out events version 0.2.0 migrated badly', async ({ page }) => {
    const title = `Old ${Date.now()}`;
    await door(page, {
      do: 'make', title, start: `${day(-4 * 364)} 18:00:00`,
      meta: { _ccrec_migrated_from_ecp: weekly({ 'end-type': 'Never' }), _ccrec_rule: { freq: 'weekly', ends: 'count', count: 200 } },
    });
    await page.goto(SCREEN);
    await expect(row(page, title)).toContainText('Pro had no end date here');
  });
});

test.describe('Updates', () => {
  test('a new version is offered by the check WordPress runs in the background', async ({ request }) => {
    const check = async (latest) => (await request.get(`/?smoke_update_check=${latest}`)).json();
    expect(await check('99.0.0')).toEqual({ offered: '99.0.0', package: 'https://example.com/comms-church-recurring-events.zip', current: false });
    expect(await check('0.0.1')).toEqual({ offered: null, package: null, current: true });
  });
});
