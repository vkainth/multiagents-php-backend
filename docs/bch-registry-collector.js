const puppeteer = require('puppeteer-core');
const fs = require('fs');

/**
 * BC Housing Licensed Residential Builders — public registry scraper.
 *
 * Two stages. The search page already carries every match as an anchor whose text is
 * "<licence#>  <company>", so the list costs one page load. Detail then comes from the
 * same POST the page's own click handler fires:
 *   POST /Shared/LicenceSelected   iLicenceNumber=<n>&sPartialPrefix=LicenceDetailsViewModel
 * which returns a small HTML partial. Calling it from inside the page keeps the session
 * cookie and antiforgery context, and is far lighter on their server than driving 1,500+
 * real clicks.
 *
 * Deliberately polite: strictly sequential, DELAY_MS between calls, and resumable — every
 * record is appended to JSONL as it arrives, so a re-run skips what it already has rather
 * than re-requesting it.
 */
const SEARCH_URL = process.argv[2];
const OUT        = process.argv[3] || '/out/builders.jsonl';
const DELAY_MS   = parseInt(process.env.DELAY_MS || '350', 10);
const LIMIT      = parseInt(process.env.LIMIT || '0', 10);   // 0 = all

const sleep = ms => new Promise(r => setTimeout(r, ms));

function parseDetail(html) {
  const lines = html
    .replace(/<script[\s\S]*?<\/script>/g, '')
    .replace(/<br\s*\/?>/gi, '\n')
    .replace(/<[^>]+>/g, '\n')
    .split('\n')
    .map(s => s.replace(/&amp;/g,'&').replace(/&#39;/g,"'").replace(/&quot;/g,'"').replace(/&nbsp;/g,' ').trim())
    .filter(s => s.length > 0);

  const LABELS = ['Incorporation #:','Licence #:','Licence Type:','Status:','Expiry Date:',
                  'Closed Date:','Person responsible for the company:','Contact Information:'];
  const isLabel = s => LABELS.some(l => l.toLowerCase() === s.toLowerCase());

  // Value is the line after the label — unless that line is itself the next label, which is
  // how an empty field (e.g. Closed Date on an active licence) renders.
  const after = label => {
    const i = lines.findIndex(l => l.toLowerCase() === label.toLowerCase());
    if (i === -1) return null;
    const v = lines[i + 1];
    return (!v || isLabel(v)) ? null : v;
  };

  const out = { company: lines[0] || null };
  out.incorporation = after('Incorporation #:');
  out.licence       = after('Licence #:');
  out.licence_type  = after('Licence Type:');

  // Status is two lines: "In Good Standing :" then the approval state ("Approved").
  const si = lines.findIndex(l => /^Status:$/i.test(l));
  if (si !== -1) {
    out.status = (lines[si + 1] || '').replace(/\s*:\s*$/, '').trim() || null;
    const nxt = lines[si + 2];
    out.status_detail = (nxt && !isLabel(nxt)) ? nxt : null;
  } else { out.status = null; out.status_detail = null; }

  out.expiry_date = after('Expiry Date:');
  out.closed_date = after('Closed Date:');
  out.responsible = after('Person responsible for the company:');

  // Contact block. Phones appear as both "(604) 710-6645 Label" and "604-771-0299 Label";
  // the trailing label distinguishes main / fax / alternate, which are worth their own
  // columns rather than one blob.
  out.phone = null; out.fax = null; out.phone_alt = null;
  out.address = null; out.city = null; out.province = null; out.postal = null; out.website = null;

  const ci = lines.findIndex(l => /^Contact Information:/i.test(l));
  if (ci !== -1) {
    const addr = [];
    for (const l of lines.slice(ci + 1)) {
      if (isLabel(l)) break;
      const ph = l.match(/^(\(?\d{3}\)?[-.\s]?\d{3}[-.\s]?\d{4})\s*(.*)$/);
      if (ph) {
        const num = ph[1].trim(), kind = (ph[2] || '').toLowerCase();
        if (/fax/.test(kind)) out.fax = num;
        else if (/alternate/.test(kind)) out.phone_alt = num;
        else if (!out.phone) out.phone = num;
        continue;
      }
      if (/^(www\.|https?:\/\/)/i.test(l)) { out.website = l; continue; }
      if (/@/.test(l) && !/\s/.test(l)) { out.email = l; continue; }
      addr.push(l);
    }
    // Last address line is "City, Province Postal"; anything before it is the street.
    if (addr.length) {
      const last = addr[addr.length - 1];
      const m = last.match(/^(.*?),\s*([^,]+?)\s+([A-Za-z]\d[A-Za-z]\s?\d[A-Za-z]\d)$/);
      if (m) {
        out.city = m[1].trim(); out.province = m[2].trim(); out.postal = m[3].toUpperCase().replace(/\s+/,' ');
        out.address = addr.slice(0, -1).join(', ') || null;
      } else {
        out.address = addr.join(', ');
      }
    }
  }
  return out;
}

// Field labels are rendered as their own text nodes followed by the value, so the partial
// flattens to a clean label/value sequence.
(async () => {
  const done = new Set();
  if (fs.existsSync(OUT)) {
    for (const line of fs.readFileSync(OUT, 'utf8').split('\n')) {
      if (!line.trim()) continue;
      try { done.add(String(JSON.parse(line).licence_no)); } catch {}
    }
    console.log(`resuming — ${done.size} already captured`);
  }

  const br = await puppeteer.launch({ executablePath: '/usr/bin/chromium-browser',
    args: ['--no-sandbox', '--disable-gpu', '--ignore-certificate-errors'] });
  const p = await br.newPage();
  await p.setUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36');
  await p.goto(SEARCH_URL, { waitUntil: 'networkidle2', timeout: 120000 });

  const list = await p.evaluate(() =>
    [...document.querySelectorAll('a[href="javascript:void(0)"]')]
      .map(a => (a.textContent || '').trim())
      .map(t => { const m = t.match(/^(\d{3,7})\s+(.*)$/s); return m ? { licence_no: m[1], name: m[2].trim() } : null; })
      .filter(Boolean));
  console.log(`found ${list.length} licensees in the result list`);

  const todo = list.filter(x => !done.has(x.licence_no));
  const work = LIMIT > 0 ? todo.slice(0, LIMIT) : todo;
  console.log(`fetching detail for ${work.length}`);

  const fh = fs.openSync(OUT, 'a');
  let ok = 0, fail = 0;
  for (let i = 0; i < work.length; i++) {
    const { licence_no, name } = work[i];
    try {
      const res = await p.evaluate(async (n) => {
        const r = await fetch('/Shared/LicenceSelected', { method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest' },
          body: 'iLicenceNumber=' + encodeURIComponent(n) + '&sPartialPrefix=LicenceDetailsViewModel' });
        return { status: r.status, text: await r.text() };
      }, licence_no);

      if (res.status !== 200) { fail++; console.log(`  ! ${licence_no} HTTP ${res.status}`); }
      else {
        const rec = { licence_no, list_name: name, ...parseDetail(res.text), fetched_at: new Date().toISOString() };
        fs.writeSync(fh, JSON.stringify(rec) + '\n');
        ok++;
      }
    } catch (e) { fail++; console.log(`  ! ${licence_no} ${String(e.message).slice(0, 80)}`); }

    if ((i + 1) % 50 === 0) console.log(`  ${i + 1}/${work.length}  ok=${ok} fail=${fail}`);
    await sleep(DELAY_MS);
  }
  fs.closeSync(fh);
  console.log(`DONE ok=${ok} fail=${fail} total_in_file=${done.size + ok}`);
  await br.close();
})();
