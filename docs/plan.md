# AI Ready Check: plan

**Goal:** a free page agencies upload to their own hosting. Visitors enter a web address, see a score out of 100 with five fixes, and can ask for the full report by email. The agency gets the lead.

**Not in version 1:** asking ChatGPT, Claude or Perplexity whether they recommend a business (needs paid AI access), checking more than one page, and any AI account or API key.

**Approach:** plain PHP 8.0+ with no framework, no database and no install step. A Python tool needs a server most agencies do not have. A WordPress plugin would only work on WordPress.

## Scoring (100 points)

| Area | Check | Points |
|---|---|---|
| AI access (25) | AI search crawlers allowed in robots.txt | 15 |
| | Page not marked noindex | 5 |
| | Secure address (https) | 3 |
| | Sitemap found | 2 |
| Readable content (25) | Enough text without JavaScript | 15 |
| | Meta description | 5 |
| | Images described with alt text | 5 |
| Business details (20) | Business schema | 8 |
| | Name, phone and address in that schema | 6 |
| | Phone number on the page | 3 |
| | Email or contact link on the page | 3 |
| Page structure (15) | Clear title | 3 |
| | One main heading | 3 |
| | Section headings | 3 |
| | Page language set | 2 |
| | Common questions answered | 4 |
| Trust signals (15) | About page linked | 5 |
| | Reviews in text or schema | 5 |
| | Social profiles linked | 3 |
| | Privacy page linked | 2 |

Shown for information, with no points: AI training crawlers (blocking them is a fair choice) and llms.txt (its benefit is not proven).

## Rules

- Only public web addresses can be checked. Private and internal addresses are refused, including after a redirect.
- Each visitor can run 10 checks and request 3 reports an hour.
- Leads and settings are saved in `data/`, in files that show nothing when opened in a browser.
- The settings page needs a password. Five wrong tries lock it for 15 minutes.
- If the report email cannot be sent, the visitor still sees the full report on the page and the lead is still saved.
