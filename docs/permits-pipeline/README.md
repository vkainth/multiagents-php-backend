# Burnaby multiplex permits → BC Housing builder contacts

Finds duplex / fourplex / sixplex building permits issued by the City of Burnaby and
attaches the builder's licence and contact details from the BC Housing public registry.

## Run

1. **Permit reports** — scrape the links from
   `burnaby.ca/services-and-payments/permits-and-applications/building-permits-issued-and-tabulation-reports`
   and download each PDF (262 daily reports covering ~12 months).
2. **PDF → text**: `pdftotext -layout` (the `pdftools` image built from alpine +
   poppler-utils; this host has no pdftotext and its TLS stack cannot reach the BC Housing
   certificate chain either, so both steps run in containers).
3. **Parse + classify**: `parse_permits.php` — `parseReport()` then `classify()`.
4. **Registry index**: `bchindex.js` pulls all 26,031 licensees in one page load.
5. **Match**: `match.php` — normalised exact matching, no fuzzy.
6. **Top up details**: `fetch_ids.js` for licences not already held.
7. **Export**: `build_csv.php`.

## Why it is built this way

- **`N Primary Dwelling Units`, not `Total units`.** Burnaby counts a secondary suite in
  the total, so "1 Primary Dwelling Unit, 1 Secondary Suite (Total units: 2)" is a house
  with a suite, not a duplex — and "3 Primary Dwelling Units, 1 Secondary Suite (Total: 4)"
  is a triplex, not a fourplex. Using the total mislabels both.
- **Whole registry index in one request.** There is no company-name GET parameter — passing
  one returns the full 26,031 rows regardless — so pulling the index once and matching
  locally is both lighter on BC Housing and more reliable than 132 form submissions.
- **No fuzzy matching.** Names are matched on a normalised key (case, punctuation,
  corporate suffix) plus a space-insensitive variant for "B.C." vs "BC", and either side of
  a "DBA". Anything that does not match exactly is left blank: a wrong builder's phone
  number is worse than an empty cell.

## Coverage of the current pull (249 permits, Oct 2025 – Oct 2026)

| field | coverage |
|---|---|
| licence + phone + owners | 88% |
| alternate phone | 44% |
| fax | 17% |
| website | 10% |
| **email** | **1%** — the registry simply does not collect it |

31 permits are unmatched: individuals acting as their own contractor, names truncated by
the PDF's fixed-width column, and a few firms genuinely absent from the registry.
