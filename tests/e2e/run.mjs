// End-to-end tests against a real WHMCS and a real Turmite server in demo mode.
//
//   node run.mjs setup                    makes the gateway through the admin area. Run it one time, before the others.
//   node run.mjs [regular expression]     runs the tests whose names match, some at the same time
//
// Start both first: turmite-testbed up, shop.sh up, build.sh, shop.sh deploy. Use the same TESTBED_NAME, TESTBED_PORT, SHOP_NAME and SHOP_PORT
// for each command. Screenshots go to SCREENSHOTS (default: no screenshots).
// BROWSER=chrome uses the installed Chrome.
import { execFile, execFileSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { chromium } from 'playwright';

const here = dirname(fileURLToPath(import.meta.url));
const name = process.env.SHOP_NAME ?? 'tm-whmcs';
const port = Number(process.env.SHOP_PORT ?? 18650);
const shop = `http://localhost:${port}`;
const password = 'Turmite-testbed-only-1';
const shots = process.env.SCREENSHOTS;
if (shots) mkdirSync(shots, { recursive: true });

const exec = promisify(execFile);
const run = async (file, ...args) => (await exec(file, args, { encoding: 'utf8' })).stdout.trim();
// The testbed has one cookie file, so its commands run one after the other.
let queue = Promise.resolve();
const testbed = (...args) => (queue = queue.catch(() => {}).then(() => run(join(here, 'turmite-testbed'), ...args)));
const mariadb = (...args) => run('docker', 'exec', `${name}-db`, 'mariadb', '-h127.0.0.1', `-P${port + 1}`, '-uroot', '-pshop', '-N', 'whmcs', ...args);
const sql = (query) => mariadb('-e', query);
const env = Object.fromEntries(execFileSync(join(here, 'turmite-testbed'), ['env'], { encoding: 'utf8' }).trim().split('\n').map((line) => line.split(/=(.*)/s).slice(0, 2)));

const sleep = (ms) => new Promise((done) => setTimeout(done, ms));
const assert = (ok, message) => {
  if (!ok) throw new Error(message);
};
const equal = (got, want, what) => assert(String(got) === String(want), `${what}: want ${want}, got ${got}`);
async function until(read, want, what) {
  let got;
  for (let i = 0; i < 80; i++) {
    got = await read();
    if (String(got) === String(want)) return;
    await sleep(250);
  }
  equal(got, want, what);
}

const browser = await chromium.launch({ channel: process.env.BROWSER });
async function open(width = 1280) {
  const context = await browser.newContext({ viewport: { width, height: 1000 }, locale: 'en-US' });
  await context.route((url) => url.hostname !== 'localhost', (route) => route.abort());
  const page = await context.newPage();
  page.setDefaultTimeout(8000);
  return page;
}
const shot = (page, file) => shots && page.screenshot({ path: join(shots, `${file}.png`), fullPage: true });

const status = (id) => sql(`select status from tblinvoices where id=${id}`);
const money = (id) => sql(`select coalesce(group_concat(transid,':',amountin,':',amountout order by id),'') from tblaccounts where invoiceid=${id} and transid<>''`);
const credit = (o) => sql(`select credit from tblclients where id=${o.client}`);
const log = (id) => sql(`select coalesce(group_concat(result order by id),'') from tblgatewaylog where data like '%invoiceid => ${id}\\n%' or data like '%"invoiceid":${id},%'`);
const sales = (id) => sql(`select coalesce(group_concat(id order by expires_at),'') from mod_turmite_invoices where invoice_id=${id}`);

/** A client with an unpaid invoice. */
const invoice = async (...args) => JSON.parse(await run('docker', 'exec', '-u', 'www-data', name, 'php', 'tm-case.php', ...args));
/** The same, with the page of the invoice open. */
async function visit(...args) {
  const o = await invoice(...args);
  o.page = await open();
  await o.page.goto(o.signIn);
  await o.page.goto(`${shop}/viewinvoice.php?id=${o.id}`);
  return o;
}
/** Clicks the pay button of the invoice and goes to the Turmite invoice. */
async function pay(o) {
  await o.page.goto(`${shop}/viewinvoice.php?id=${o.id}`);
  await o.page.getByRole('button', { name: 'Pay Now' }).click();
  // Turmite opens the payment page at once when a payment of the invoice has funds.
  await o.page.waitForURL(`${env.TURMITE_URL}/**`);
  o.sale = (await sales(o.id)).split(',').at(-1);
  o.url = o.page.url();
  return o;
}
const order = async (...args) => pay(await visit(...args));

function ipn(body, { secret = env.TURMITE_IPN_SECRET, time = Math.floor(Date.now() / 1000), headers } = {}) {
  const raw = typeof body === 'string' ? body : JSON.stringify(body);
  return fetch(`${shop}/modules/gateways/callback/turmite.php`, {
    method: 'POST',
    redirect: 'manual',
    body: raw,
    headers: headers ?? {
      'content-type': 'application/json',
      'x-turmite-timestamp': String(time),
      'x-turmite-signature': `v1=${createHmac('sha256', secret).update(`${time}.${raw}`).digest('hex')}`,
    },
  }).then(async (r) => {
    // A PHP notice in the answer is an error too.
    JSON.parse(await r.text());
    return r.status;
  });
}
let nextPayment = Date.now() * 1000;
const payment = (o, state, change = {}) => ({
  payment_id: nextPayment++, payment_status: state, order_id: String(o.id), invoice_id: Number(o.sale), price_amount: o.total, price_currency: 'usd',
  pay_amount: 0.001, actually_paid: 0.001, pay_currency: 'btc', network: 'btc', payin_hash: null, updated_at: new Date().toISOString(), ...change,
});
const at = (seconds) => new Date(Date.now() + seconds * 1000).toISOString();

async function setup(page) {
  await sql("delete from tblpaymentgateways where gateway='turmite'");
  await page.goto(`${shop}/admin/login.php`);
  await page.fill('input[name=username]', 'admin');
  await page.fill('input[name=password]', password);
  await page.click('[type=submit]');
  await page.waitForLoadState('domcontentloaded');
  const agree = page.getByText('I AGREE', { exact: true });
  if (await agree.count()) {
    await agree.click();
    await page.waitForLoadState('domcontentloaded');
  }
  const confirm = async () => {
    const field = page.locator('input[type=password]:visible').first();
    if (await page.getByText('Confirm password to continue').count()) {
      await field.fill(password);
      await page.getByRole('button', { name: 'Confirm Password' }).click();
      await page.waitForLoadState('domcontentloaded');
    }
  };
  await page.goto(`${shop}/admin/configgateways.php`);
  await confirm();
  await page.goto(`${shop}/admin/index.php?rp=/admin/apps/search`);
  await page.locator('input[type=text]:visible, input[type=search]:visible').last().fill('turmite');
  const activate = page.locator('.management-buttons button:visible', { hasText: 'Activate' });
  // A click before the scripts are ready opens the JSON of the card.
  await page.waitForFunction(() => window.jQuery && document.readyState === 'complete');
  // WHMCS gets the list of the other apps from its own server first.
  await page.locator('a[href$="gateways.turmite"]:visible').first().click({ timeout: 30000 });
  await activate.waitFor();
  await sleep(500);
  await shot(page, 'app');
  await activate.click();
  await page.waitForURL(/configgateways/);
  await page.waitForLoadState('domcontentloaded');
  const form = page.locator('form', { has: page.locator('input[name="field[turmiteUrl]"]') });
  const fill = (key, value) => form.locator(`input[name="field[${key}]"]`).fill(value);
  const save = async () => {
    const answer = page.waitForResponse((r) => r.request().method() === 'POST');
    answer.catch(() => {});
    // The page folds the settings after a reload.
    if (!(await form.locator('[type=submit]').isVisible())) await page.locator('.fa-edit, .fa-pen-to-square, .fa-pencil').last().click();
    await form.locator('[type=submit]').click();
    return (await answer).text();
  };
  await fill('turmiteUrl', 'ftp://nope');
  await fill('apiKey', env.TURMITE_API_KEY);
  await fill('ipnSecret', env.TURMITE_IPN_SECRET);
  assert((await save()).includes('The Turmite URL must look like'), 'a wrong URL is refused');
  await page.getByText('The Turmite URL must look like').first().waitFor();
  await shot(page, 'settings-wrong');
  await fill('turmiteUrl', `${env.TURMITE_URL}/`);
  await fill('apiKey', env.TURMITE_API_KEY);
  await fill('ipnSecret', env.TURMITE_IPN_SECRET);
  // The second time, the form sends the masked secrets.
  for (const time of ['first', 'second']) {
    assert(!(await save()).includes('have not been saved'), `the ${time} save`);
    await page.goto(`${shop}/admin/configgateways.php`);
    equal(await form.locator('input[name="field[turmiteUrl]"]').inputValue(), `${env.TURMITE_URL}/`, 'saved URL');
    const html = await page.content();
    assert(!html.includes(env.TURMITE_API_KEY) && !html.includes(env.TURMITE_IPN_SECRET), 'the page shows a secret');
  }
  await shot(page, 'settings');
}

const tests = {
  async 'paid, and the same IPN again'() {
    const o = await order('6.50');
    await shot(o.page, 'turmite');
    const paid = JSON.parse(await testbed('pay', String(o.id)));
    await until(() => status(o.id), 'Paid', 'status');
    equal(await money(o.id), `${paid.payment_id}:6.50:0.00`, 'transactions');
    await o.page.goto(`${shop}/viewinvoice.php?id=${o.id}`);
    await shot(o.page, 'paid');
    equal(await ipn(payment(o, 'finished', { payment_id: Number(paid.payment_id), actually_paid: paid.actually_paid, updated_at: paid.updated_at })), 200, 'repeat');
    equal(await money(o.id), `${paid.payment_id}:6.50:0.00`, 'transactions after the repeat');
    equal(await credit(o), '0.00', 'credit balance');
  },

  async 'order form'() {
    const o = await visit('1.00');
    await o.page.goto(`${shop}/cart.php?a=add&pid=1`);
    await o.page.goto(`${shop}/cart.php?a=confproduct&i=0`);
    await o.page.waitForFunction(() => window.jQuery && document.readyState === 'complete');
    await o.page.locator('#btnCompleteProductConfig').click();
    await o.page.waitForURL(/a=view/);
    await o.page.goto(`${shop}/cart.php?a=checkout`);
    await o.page.locator('input[name=paymentmethod][value=turmite]').check({ force: true });
    await shot(o.page, 'checkout');
    await o.page.locator('#btnCompleteOrder').click();
    await o.page.waitForURL(`${env.TURMITE_URL}/i/**`, { timeout: 15000 });
    const id = await sql(`select max(id) from tblinvoices where userid=${o.client}`);
    await testbed('pay', id);
    await until(() => status(id), 'Paid', 'status');
    equal(await money(id).then((m) => m.split(':')[1]), '6.50', 'amount');
  },

  async 'return before the payment'() {
    const o = await order();
    await o.page.goto(`${shop}/viewinvoice.php?id=${o.id}&paymentinititated=true`);
    await o.page.getByText('Your payment has been initiated successfully').waitFor();
    await shot(o.page, 'return');
    equal(await status(o.id), 'Unpaid', 'status');
    equal(await money(o.id), '', 'transactions');
  },

  async 'half, then the rest'() {
    const o = await order();
    await testbed('pay', String(o.id), 'btc', '0.5');
    // The updates can arrive in the wrong order.
    await until(async () => (await log(o.id)).includes('Partially paid'), true, 'gateway log');
    equal(await status(o.id), 'Unpaid', 'status after the half');
    await pay(o);
    equal(o.url, (await pay(o)).url, 'the client comes back to the same Turmite invoice');
    equal((await sales(o.id)).split(',').length, 1, 'Turmite invoices');
    await testbed('pay', String(o.id), 'btc', '0.5');
    await until(() => status(o.id), 'Paid', 'status');
    equal((await money(o.id)).split(':')[1], '10.00', 'amount');
  },

  async 'refund'() {
    const o = await order();
    const { payment_id: id } = JSON.parse(await testbed('pay', String(o.id)));
    await until(() => status(o.id), 'Paid', 'status');
    await testbed('action', String(o.id), 'refunded');
    await until(() => status(o.id), 'Refunded', 'status after the refund');
    equal(await money(o.id), `${id}:10.00:0.00,${id}-refund:0.00:10.00`, 'transactions');
    equal(await credit(o), '0.00', 'credit balance');
  },

  async 'expired, then a late payment'() {
    const o = await order();
    const p = payment(o, 'expired', { actually_paid: 0, updated_at: at(0) });
    equal(await ipn(p), 200, 'expired');
    equal(await status(o.id), 'Unpaid', 'status after the end of the payment');
    equal(await ipn({ ...p, payment_status: 'finished', actually_paid: 0.001, updated_at: at(1) }), 200, 'finished');
    equal(await status(o.id), 'Paid', 'status');
  },

  async 'requests that are not from Turmite'() {
    const o = await order();
    const p = payment(o, 'finished');
    equal(await ipn(p, { secret: 'wrong' }), 401, 'wrong secret');
    equal(await ipn(p, { headers: {} }), 401, 'no signature');
    equal(await ipn(p, { time: Math.floor(Date.now() / 1000) - 400 }), 401, 'old signature');
    equal(await ipn('not json'), 400, 'not JSON');
    equal(await ipn({ type: 'test' }), 200, 'test event');
    equal(await ipn({ ...p, order_id: '999999' }), 404, 'unknown invoice');
    equal(await ipn({ ...p, order_id: `${o.id} or 1=1` }), 404, 'an order ID that is no number');
    equal(await status(o.id), 'Unpaid', 'status');
    equal(await money(o.id), '', 'transactions');
  },

  async 'payments that do not agree with the invoice'() {
    const o = await order();
    const other = await order('99.00');
    for (const change of [{ price_amount: 1 }, { price_currency: 'eur' }, { invoice_id: Number(other.sale) }, { invoice_id: null }]) {
      equal(await ipn(payment(o, 'finished', change)), 200, JSON.stringify(change));
    }
    equal(await status(o.id), 'Unpaid', 'status');
    equal(await money(o.id), '', 'transactions');
    equal(await log(o.id), 'Rejected,Rejected,Rejected,Rejected', 'gateway log');
  },

  async 'the same IPN at the same moment'() {
    const o = await order();
    const p = payment(o, 'finished');
    equal(await Promise.all([1, 2, 3, 4, 5].map(() => ipn(p))), '200,200,200,200,200', 'answers');
    equal(await money(o.id), `${p.payment_id}:10.00:0.00`, 'transactions');
    equal(await credit(o), '0.00', 'credit balance');
  },

  async 'a second payment'() {
    const o = await order();
    equal(await ipn(payment(o, 'finished')), 200, 'first');
    const second = payment(o, 'finished');
    equal(await ipn(second), 200, 'second');
    equal(await status(o.id), 'Paid', 'status');
    equal(await credit(o), '10.00', 'credit balance');
    equal(await ipn({ ...second, payment_status: 'refunded', updated_at: at(5) }), 200, 'refund of the second');
    equal(await status(o.id), 'Paid', 'status after the refund of the second');
    equal(await sql(`select count(*) from tblactivitylog where userid=${o.client} and description like 'Turmite payment%'`), 2, 'activity log');
  },

  async 'canceled invoice'() {
    const o = await order();
    await sql(`update tblinvoices set status='Cancelled' where id=${o.id}`);
    await o.page.goto(`${shop}/viewinvoice.php?id=${o.id}`);
    equal(await o.page.getByRole('button', { name: 'Pay Now' }).count(), 0, 'pay buttons');
    const p = payment(o, 'finished');
    equal(await ipn(p), 200, 'finished');
    equal(await ipn({ ...p, updated_at: at(5), actually_paid: 0.002 }), 200, 'more money');
    equal(await status(o.id), 'Cancelled', 'status');
    equal(await credit(o), '10.00', 'credit balance');
    equal(await sql(`select count(*) from tblaccounts where transid='${p.payment_id}'`), 1, 'transactions');
  },

  async 'an older update after a newer one'() {
    const o = await order();
    const p = payment(o, 'finished', { updated_at: at(5) });
    equal(await ipn(p), 200, 'finished');
    equal(await ipn({ ...p, payment_status: 'partially_paid', actually_paid: 0.0005, updated_at: at(0) }), 200, 'older');
    equal(await ipn({ ...p, actually_paid: 0.002, updated_at: at(9) }), 200, 'more money');
    equal(await status(o.id), 'Paid', 'status');
    equal(await money(o.id), `${p.payment_id}:10.00:0.00`, 'transactions');
  },

  async 'the balance changes'() {
    const o = await order();
    const first = o.url;
    equal((await pay(o)).url, first, 'the second click opens the same Turmite invoice');
    await run('docker', 'exec', '-u', 'www-data', name, 'php', '-r',
      `$_SERVER["SERVER_NAME"]="localhost"; require "init.php"; localAPI("AddInvoicePayment", ["invoiceid"=>${o.id}, "transid"=>"bank-${o.id}", "gateway"=>"turmite", "amount"=>"4.00"], "admin");`);
    assert((await pay(o)).url !== first, 'a new Turmite invoice for the rest');
    await testbed('pay', String(o.id));
    await until(() => status(o.id), 'Paid', 'status');
    equal((await money(o.id)).split(',')[1].split(':')[1], '6.00', 'amount of the rest');
  },

  async 'add funds'() {
    const o = await order('25.00', 'funds');
    await testbed('pay', String(o.id));
    await until(() => status(o.id), 'Paid', 'status');
    await until(() => credit(o), '25.00', 'credit balance');
  },

  async 'payment link'() {
    const o = await visit();
    const post = (fields) => fetch(`${shop}/modules/gateways/turmite/pay.php`, { method: 'POST', redirect: 'manual', body: new URLSearchParams(fields) });
    const token = await o.page.locator('input[name=paytoken]').getAttribute('value');
    equal((await post({ invoiceid: String(o.id + 1), paytoken: token })).status, 403, 'the token of another invoice');
    equal((await post({ invoiceid: String(o.id) })).status, 403, 'no token');
    equal((await fetch(`${shop}/modules/gateways/turmite/pay.php`)).status, 403, 'no form');
    equal(await sql('select count(*) from mod_turmite_invoices where invoice_id=' + o.id), 0, 'Turmite invoices');
    for (const file of ['autoload', 'src/Api', 'src/Store', 'src/InvoiceUpdater']) {
      const body = await (await fetch(`${shop}/modules/gateways/turmite/${file}.php`)).text();
      assert(!/error|warning|notice/i.test(body), `${file}: ${body}`);
    }
  },
};

// These change the shop for all tests, so they run alone.
const alone = {
  async 'convert to another currency'() {
    const convert = (id) => sql(`delete from tblpaymentgateways where gateway='turmite' and setting='convertto'; insert into tblpaymentgateways (gateway,setting,value,\`order\`) values ('turmite','convertto','${id}',1)`);
    await convert(await sql("select id from tblcurrencies where code='EUR'"));
    try {
      const o = await order();
      equal(await sql(`select concat(price_amount,price_currency,credit_amount) from mod_turmite_invoices where invoice_id=${o.id}`), '5.00eur10.00', 'price');
      await testbed('pay', String(o.id));
      await until(() => status(o.id), 'Paid', 'status');
      equal((await money(o.id)).split(':')[1], '10.00', 'amount');
    } finally {
      await convert('');
    }
  },

  async 'WHMCS cannot save the payment'() {
    const o = await order();
    const p = payment(o, 'finished');
    await mariadb('--delimiter=//', '-e', "create trigger fail_paid before insert on tblaccounts for each row begin signal sqlstate '45000'; end//");
    try {
      equal(await ipn(p), 500, 'answer');
    } finally {
      await sql('drop trigger fail_paid');
    }
    equal(await status(o.id), 'Unpaid', 'status after the error');
    equal(await ipn(p), 200, 'second try');
    equal(await status(o.id), 'Paid', 'status');
    equal(await money(o.id), `${p.payment_id}:10.00:0.00`, 'transactions');
  },

  async 'an error after WHMCS saved the payment'() {
    const o = await order();
    const p = payment(o, 'finished');
    await mariadb('--delimiter=//', '-e', "create trigger fail_state before insert on mod_turmite_payments for each row begin signal sqlstate '45000'; end//");
    try {
      equal(await ipn(p), 500, 'answer');
    } finally {
      await sql('drop trigger fail_state');
    }
    equal(await status(o.id), 'Paid', 'status after the error');
    equal(await ipn(p), 200, 'second try');
    equal(await money(o.id), `${p.payment_id}:10.00:0.00`, 'transactions');
    equal(await ipn({ ...p, payment_status: 'refunded', updated_at: at(5) }), 200, 'refund');
    equal(await status(o.id), 'Refunded', 'status after the refund');
  },

  async 'the gateway is not active'() {
    const o = await order();
    await sql("update tblpaymentgateways set setting='type-off' where gateway='turmite' and setting='type'");
    try {
      equal(await ipn(payment(o, 'finished')), 503, 'answer');
    } finally {
      await sql("update tblpaymentgateways set setting='type' where gateway='turmite' and setting='type-off'");
    }
    equal(await money(o.id), '', 'transactions');
  },

  async 'the Turmite server refuses the request'() {
    const o = await visit();
    const url = (value) => sql(`update tblpaymentgateways set value='${value}' where gateway='turmite' and setting='turmiteUrl'`);
    for (const wrong of ['http://localhost:9', `${env.TURMITE_URL}/nope`]) {
      await url(wrong);
      try {
        await o.page.goto(`${shop}/viewinvoice.php?id=${o.id}`);
        await o.page.getByRole('button', { name: 'Pay Now' }).click();
        await o.page.getByText('Unfortunately your payment attempt was not successful').waitFor();
      } finally {
        await url(`${env.TURMITE_URL}/`);
      }
    }
    await shot(o.page, 'refused');
    equal(await log(o.id), 'No Turmite invoice,No Turmite invoice', 'gateway log');
  },
};

const wanted = process.argv[2] ?? '';
let failures = 0;
if (wanted === 'setup') {
  const page = await open(1440);
  try {
    await setup(page);
    console.log('ok    install and settings');
  } catch (e) {
    failures++;
    await shot(page, 'setup-failed');
    console.log(`FAIL  install and settings: ${e.message}`);
  }
} else {
  await run('docker', 'cp', '-q', join(here, 'case.php'), `${name}:/var/www/html/tm-case.php`);
  const select = (list) => Object.entries(list).filter(([title]) => new RegExp(wanted).test(title));
  const worker = async (todo) => {
    for (let next = todo.shift(); next; next = todo.shift()) {
      const [title, test] = next;
      try {
        await test();
        console.log(`ok    ${title}`);
      } catch (e) {
        failures++;
        console.log(`FAIL  ${title}: ${e.message.split('\n').slice(0, 4).join(' | ')}`);
      }
    }
  };
  const together = select(tests);
  await Promise.all(Array.from({ length: 7 }, () => worker(together)));
  await worker(select(alone));
}
await browser.close();
process.exit(failures ? 1 : 0);
