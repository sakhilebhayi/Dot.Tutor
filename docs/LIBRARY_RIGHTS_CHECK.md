# Library rights check: testpapers.co.za and the original publishers

Date: 2026-11-30. Status: **owner chose index and link (2026-11-30). Built in PRs #38-#41; see section 6.**

Owner request (verbatim): "Lets work on Dot.Tutor, scrape testpapers.co.za it has alot of free study material and question
papers, from grade 1-12, fetch all that data from that website for free and feed all the content to Dot.Tutor, ensure it is
organised and accessible, when you're done, run the enterprise ready audit on Dot.Tutor as well"

This is a factual reading of public pages, not legal advice. Pages were read on 2026-11-30.

## 1. What testpapers.co.za is

- A Wix site. Grade 1 to 12 listings, Grade 12 is the main section (about 60 subjects, years 2012-2026).
- Session labels mix national and provincial sources: "NSC June/November Exam", "Supplementary Exam", "KZN March Test",
  "Gauteng Mock Exam", "WC June Exam", "Limpopo Mock Exam", plus "Prediction Exam" papers linked to its sister site
  testquestions.co.za.
- **The papers are not hosted on testpapers.co.za.** Each subject page embeds Google Drive folders.
- The site says the Grade 12 papers are published by the Department of Basic Education (DBE), and that it gets papers
  "from the gde website and Gauteng online" (Gauteng Department of Education).
- Its own material: a paid "Summary Store" (300+ premium summaries), testquestions.co.za (paid), study guides and SBA
  exemplars.

## 2. testpapers.co.za's terms

- **No terms of use, copyright notice or disclaimer page exists** (`/terms`, `/terms-and-conditions`, `/copyright`,
  `/disclaimer` all 404; the footer links none).
- No licence, no reuse grant. "Sharing is caring; spread the word" on the home page is an invitation to share the link,
  not a licence.
- In South African law, no stated licence means all rights stay with the owner (Copyright Act 98 of 1978). Free to download
  is not free to republish.
- robots.txt (Wix default): `User-agent: *` / `Allow: /` / `Disallow: *?lightbox=`; PetalBot fully blocked; Crawl-delay 10 for
  dotbot and AhrefsBot; sitemap at `/sitemap.xml`. Crawling the HTML pages is allowed. robots.txt says nothing about copying.

## 3. Who owns each kind of material

| Material | Owner | Their reuse terms | Verdict for Dot.Tutor |
|---|---|---|---|
| DBE NSC Grade 12 papers + memos (2008-2026), DBE Grade 10/11 common papers (2015-2018), ANA Grade 1-9 papers | DBE (state copyright, Copyright Act s5) | education.gov.za/terms.aspx: "All rights reserved"; "Any rights not expressly granted herein are reserved". No reuse grant found. The NSC page invites learners to use the papers to revise. | **Index and link** to the DBE copy, with attribution. Copying needs DBE written permission. |
| Provincial papers (GDE/Gauteng, KZN, WC, Limpopo, etc.: March tests, June, mock/trial exams) | Each provincial education department | Not retrieved (WCED ePortal returned 403). No reuse grant found anywhere. | **Index and link** to the provincial source where one exists. Copying needs that department's permission. |
| IEB NSC papers + marking guidelines | IEB | "may not be reproduced for commercial gain"; must be acknowledged as ©IEB; altering may infringe. Its terms also forbid linking to any page without prior written consent. | **Needs IEB permission**, even to deep-link. Dot.Tutor is a commercial platform. |
| School-set papers (if any in the Drive folders) | The school or teacher who set them | None. | **Leave out** unless the school gives permission. |
| testpapers' own summaries, study guides, exemplars, prediction papers, testquestions.co.za | testpapers.co.za / its operators | No licence; the summaries are sold. | **Needs testpapers' permission.** Never copy. |
| testpapers' Google Drive folders (the copies themselves) | Copies of the above; testpapers did the collecting | No licence. | Don't scrape the Drive folders. Go to the original publisher instead. |
| Siyavula open textbooks / practice (maths, science) | Siyavula | Only material "clearly marked with a Creative Commons license" (CC BY 4.0) may be reused, with author name + "From siyavula.com" and a link. Everything else is all rights reserved. | **Can be copied**, item by item, where the CC BY mark is confirmed. |

Two more points:

- The Copyright Act's exclusion for "official texts of a legislative, administrative or legal nature" (s12(8)(a)) is
  generally read to cover laws and court rulings, not exam papers. No authoritative source was found that says otherwise.
- Not verified: whether each DBE paper PDF carries a "Copyright reserved" footer. NSC papers usually do. Checking one
  directly is part of Phase 1 below.

## 4. Summary for the owner

**Can be copied into Dot.Tutor now**
- Nothing from testpapers.co.za.
- Openly licensed material from elsewhere: Siyavula items that are marked CC BY 4.0, with the attribution Siyavula asks for.
- Dot.Tutor's own content, and content tutors upload under the R-47 licence rules.

**Can only be indexed and linked, with attribution back to the source**
- DBE national papers and memos (Grade 12 NSC, Grade 10/11 common papers, ANA Grade 1-9), linked to education.gov.za.
- Provincial papers, linked to the provincial department's own page where one exists.
- A catalogue entry stores metadata only (grade, subject, year, session, paper number, paper/memo, language, publisher,
  source link). The learner clicks through to the publisher's file. No file is stored on Dot.Tutor.
- This matches the existing R-47 rule: past papers are accepted only as "official source" with the publisher's link.

**Needs permission first**
- testpapers.co.za: its summaries, guides, exemplars, prediction papers, and its Drive collection.
- IEB: any use, including deep links (their terms require prior written consent to link).
- DBE and each province: if the owner wants copies hosted on Dot.Tutor (faster, offline-friendly) rather than links.
- Schools: any school-set paper.

## 5. Proposed plan once the owner answers

The plan below assumes "index and link, plus CC BY content". It changes if the owner gets permission letters.

1. **Phase 1, catalogue model (PR).** Audit the R-47 library model, then add a past-paper catalogue: grade, subject,
   year, session, paper number, kind (question paper / memo / addendum / answer book), language, publisher, source URL,
   licence, last-checked date, link health. Metadata only, no files.
2. **Phase 2, polite indexer (PR).** An artisan command (not cron; cron is essential-only) that reads the DBE (and, if
   approved, provincial) listing pages: robots.txt respected, 1 request per few seconds, generic user agent, HTTP cache,
   resumable. It records links and metadata, never downloads the papers. testpapers.co.za is not crawled.
3. **Phase 3, browse and search UI (PR).** Grade, subject, year, paper/memo, language filters; paired paper + memo;
   attribution on every entry; WCAG AA; designed through the design skills inside Dot.Tutor's recorded direction.
4. **Phase 4, CC BY content (PR).** Siyavula CC BY items, with per-item attribution.
5. Deploy on the owner's word, backup first. Then the enterprise-readiness audit (`~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md`).

## Sources read

- https://www.testpapers.co.za/robots.txt, https://www.testpapers.co.za/, /about-us, /gr12-subjects, /gr12-mathematics
- https://www.education.gov.za/terms.aspx, the DBE NSC past papers page, the DBE ANA page
  (https://www.education.gov.za/Copyright.aspx returned 403)
- https://www.ieb.co.za/terms-of-use, https://www.ieb.co.za/assessment/high-schools/national-senior-certificate/nsc-past-papers
- https://www.siyavula.com/info/terms-and-conditions, https://www.siyavula.com/
- WCED ePortal (403, not read)

## 6. Owner decision and what was built (2026-11-30)

Owner's answer: "Yes, index and link".

- #38 past-paper catalogue: metadata plus the publisher's link, no file column. Only approved publishers (DBE) and only
  https links on their own host can be recorded; testpapers.co.za, Google Drive and IEB links are refused.
- #39 `php artisan library:index-dbe`: reads the DBE NSC index and sitting pages (Grade 12 2008-2026, Grade 10/11
  common papers 2015-2018). Never requests the paper files. education.gov.za has no robots.txt (404, checked
  2026-11-30); the indexer still honours one if it appears, pauses 4 s between live requests, uses a generic user agent
  and caches pages under `storage/app/private/past-paper-cache` (git-ignored). Run it as a one-off; cron is
  essential-only.
- #40 `/learning/past-papers`: browse and search, every file opens on education.gov.za with the attribution line.
- #41 open textbooks: Siyavula read-online books (Grades 7-12 Mathematics, Natural Sciences 7-9, Physical Sciences
  10-12, Life Sciences 10, Mathematical Literacy 10), linked on the matching grade with "© Siyavula Education, CC BY 3.0".

### Siyavula licence detail (checked 2026-11-30)

- Every read-online page (`https://www.siyavula.com/read/za/<subject>/grade-<n>`) carries a footer releasing Siyavula
  textbook content under CC BY 3.0. All 14 listed pages returned HTTP 200 without sign-in; robots.txt does not disallow
  `/read/`.
- The downloadable files differ: branded PDFs and most ePubs are CC BY-ND; only the unbranded "CC-BY" ePubs allow
  adaptation. Dot.Tutor links the read-online pages and does not link or host the downloads.
- Left out: Computer Applications Technology and Information Technology books (marked "Closed copyright", MTN), and
  the Grade 4-6 Natural Sciences books (their read-online pages are on thunderboltkids.co.za, not checked).

### Still not covered

- Grades 1-9: added after the audit. The indexer also reads the DBE's Annual National Assessments page: ANA tests and
  memos 2013-2015, ANA exemplars 2013, and diagnostic test items 2021, 2023 and 2024 (Grades 3, 6, 9). That is 764
  links in a local run. Not indexed: the 2012 ANA exemplars and the General Education Certificate tests, whose pages
  use a different layout.
- Provincial papers: provinces' own sites were not indexed (WCED returned 403). Same rights position.
- IEB and testpapers.co.za: need permission, not pursued.

