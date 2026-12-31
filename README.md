# AI Ready Check

**The free AI visibility checker that agencies can put on their own website.**

**[Try the live demo](https://orientdigitalsolutions.com/ai-ready-check/)**

Visitors enter a web address and see how well ChatGPT, Claude and Perplexity can read that page: a score out of 100 and the five fixes that matter most. They can ask for the full report by email, and you get the lead.

![The checker page](docs/checker.png)

![A result with a score of 40 out of 100](docs/result.png)

- **Your branding:** your logo, colours, contact button and privacy link
- **Your leads:** saved on your own hosting, with email alerts and CSV download
- **No running costs:** no API key, AI account, database or subscription
- **Easy to install:** upload one folder to normal PHP hosting

## Install

1. Download this project and unzip it.
2. Upload the `ai-ready-check` folder to your website, next to your other files. It works beside WordPress.
3. Open `yourwebsite.com/ai-ready-check/admin.php` **straight away** and choose a password. Until you do, anyone who finds that page could choose it.
4. Add your business name, colours, contact link and email addresses.

Your checker is now at `yourwebsite.com/ai-ready-check/`.

It needs PHP 8.0 or newer with the curl, dom and mbstring extensions, which most hosts already include. If the settings page says it cannot save, set the `data` folder's permissions to 755 or 775.

## What it checks

| Area | Points | Checks |
|---|---:|---|
| AI access | 25 | AI search crawlers in robots.txt, noindex, https, sitemap |
| Readable content | 25 | Text without JavaScript, meta description, image alt text |
| Business details | 20 | Business schema, name, phone, address, contact link |
| Page structure | 15 | Title, headings, language, customer questions |
| Trust signals | 15 | About page, reviews, social profiles, privacy page |

Two things are shown with no points. Blocking AI **training** crawlers is a fair choice, and the benefit of llms.txt is not proven.

## What the score does not tell you

It is made for **business websites**. News sites, blogs and reference sites score lower because they have no business address, phone number or reviews.

The score shows whether AI tools can **read and understand** one page. It does not show whether they recommend the business. The points are our own judgement of what matters, not an official standard.

## Privacy and safety

- Emails, web addresses and scores are saved in the `data` folder on your hosting. Nothing is sent to us.
- You are responsible for the leads you collect. Link your privacy policy in the settings, and delete leads you no longer need.
- Each visitor can run 10 checks and ask for 3 reports an hour.
- Private and internal network addresses are refused.
- **Nginx:** the `.htaccess` files only work on Apache and LiteSpeed. Data files show nothing when opened, but it is still best to block `/ai-ready-check/data/` in your Nginx settings.
- **Cloudflare or another proxy:** make sure your server sees the real visitor address, or all visitors will share one hourly limit.

## Emails

Reports are sent with PHP's built-in mail. Set "Send reports from" to an address on the same domain as the website, or they may land in spam. If an email cannot be sent, the visitor still sees the full report and the lead is still saved.

## Change the scoring

Every check is in `src/Analyzer.php`. After a change, run the tests:

```
php tests/run.php
```

## Licence

MIT: free to use, change and sell with your services. The Inter and Bricolage Grotesque fonts are included under the SIL Open Font License.

Made by [Muzz](https://www.tiktok.com/@muzzbg). If it helps you, please give the project a star.
