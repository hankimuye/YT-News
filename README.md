# YT News

Build and send newsletters from WordPress using the YOOtheme Pro page builder. Start with a design you already use, pull in published articles, preview the email on desktop and mobile, and send it to confirmed subscribers. YT News creates responsive HTML and a plain-text version, with sender details and personal unsubscribe links.

**[Download YT News 1.0.0 for WordPress](https://github.com/hankimuye/YT-News/raw/main/downloads/YT_News_1.0.0.zip)** · [Setup and user guide](docs/M06-operator-guide.md) · [License](yt-news/LICENSE)

For signup forms, also [download YT Forms 1.1.0](https://github.com/hankimuye/Forms4YT/raw/main/downloads/YT_Forms_1.1.0.zip). YT Forms is optional. YT News manages lists, consent, confirmation emails and newsletter delivery.

## Install or upgrade

Use a single WordPress site with HTTPS. These are the minimum requirements for the newsletter editor and delivery.

| Component | Requirement |
| --- | --- |
| WordPress | 7.0 or later, single site |
| YOOtheme Pro | 5.0.59 or later, installed and active, supplied separately |
| PHP | 8.3 or later with mysqli and Sodium |
| Database | MySQL 8.0 or MariaDB 10.11 or later with InnoDB |
| Email | WordPress mail or a dedicated SMTP account. Dedicated SMTP requires OpenSSL and a private server key. |

1. If upgrading, check outstanding deliveries and [back up the site and matching private files](docs/M06-operator-guide.md#back-up-and-restore). Keep existing lists, forms, notices and drafts in place.
2. In WordPress, open **Plugins → Add New Plugin → Upload Plugin**. Select **YT_News_1.0.0.zip** from the download above. Choose **Install Now**, then activate the plugin. For an upgrade, choose the option to replace the installed copy. GitHub’s **Code → Download ZIP** contains the whole development repository.
3. For signup forms, install **YT_Forms_1.1.0.zip** separately the same way. Open **YT News → Dashboard** and check **Tools → Diagnostics**. After an upgrade, close any old confirmation screens and reopen saved mailings before you send.

Installation alone sends no email. A connected signup form can send confirmation emails as soon as visitors request a subscription.

## Your first newsletter

1. On the dashboard, choose **Get started** or **Start newsletter setup**. Name your list, choose its language and review the consent notice. Select a published contact page and set up confirmations. **Skip setup** keeps your progress if you want to come back later.
2. Choose a layout, then **Create and open draft**. Design the body in YOOtheme. The website header, navigation and footer stay out of the email. Choose **Library → My Layouts → Save Layout** to reuse the design. Save the draft separately.
3. Under **Settings → Email delivery**, choose your mail method. Open **Newsletters → Drafts → Preview email → Email settings** and save the subject, sender, reply address, footer contact and footer language.
4. Check the mobile, desktop and plain-text previews. A sample email is optional. **Test in a mail app (.eml)** downloads a private copy, while **Send one test email** contacts the mail service.

### Bring in articles

For a weekly issue, add a Grid for the two lead articles. Under **Newsletter posts → WordPress posts**, choose a category and **Newest first**. Enter **Start 1** and **Quantity 2**. Add a List with the same filters and **Start 3** for the next stories. You can also open an item and map public WordPress fields through **Dynamic Content**.

**Refresh articles** lets you review changes before applying them to a draft. A saved mailing keeps its original copy. Use images from the site’s Media Library and leave their width blank for automatic sizing.

The [email preview](docs/M06-operator-guide.md#design-a-newsletter) shows how interactive elements translate to email. Sliders become cards, videos become links and accordion answers stay open. Link to the website for forms, search and other interactive widgets. The full editor requires permission to edit theme options and use unfiltered HTML.

### Collect subscriptions

With YT Forms installed, add **Newsletter Subscription** to a published YOOtheme page. Choose the mailing list, check the required email and consent fields, and save the layout. Look for **Newsletter form connected**. For **Contact + Newsletter**, review the connection under **Settings → Newsletter forms**. The newsletter checkbox is optional on that preset.

For eligible signups, YT News sends a confirmation email automatically. The reader must choose **Review subscription** and then **Confirm my subscription** within 48 hours. Opening the link alone leaves the request pending. Imported addresses also start unverified. Readers can unsubscribe from a list or all newsletters without a WordPress account.

### Review and send

In Easy mode, select your lists under **Preview email → Recipients** and choose **Review and send**. Check the sender, count and exclusions. Choose **Approve and continue** and keep the page open during preparation. Verify the actual addresses before authorizing delivery.

- **Send now** from the open page and keep it open until delivery finishes.
- **Send in the background or schedule for later** for an eligible group. Check the site time zone, choose **Queue newsletter** and wait for **Queued** before closing the page. WP-Cron can run late on a quiet site.

Open **Reports → Newsletter deliveries** to check results. **Accepted by mail service** records a handoff to the provider. Check the mail log if the outcome is uncertain and avoid repeating the attempt.

## Languages and limits

YT News includes English, Dutch, German, French, Spanish, European Portuguese and Brazilian Portuguese. Your WordPress profile controls the dashboard language. Public pages use the site language. Choose the [notice and confirmation language](docs/M06-operator-guide.md#choose-a-language) per list and the footer language per draft. Your articles and saved wording stay as written.

| Limit | YT News 1.0.0 |
| --- | --- |
| Subscribers per site | 5,000 records, including blocked and unverified addresses |
| Recipients per mailing | 1,000 distinct eligible people across up to 10 lists. Overlapping memberships count once. |
| Email HTML | 100 KiB including space for both unsubscribe links |
| Default site allowance | 20 attempts per minute and 1,000 per hour, shared with checks and tests |

## Further help

- [User guide](docs/M06-operator-guide.md) covers delivery, subscriber privacy, backups and troubleshooting.
- [Installation and configuration notes](yt-news/readme.txt) are included in the plugin ZIP.
- [Development and test history](docs/) includes the [release candidate checks](docs/M06-RC7.md). Check delivery with your own mail provider before a large send.
- YT News is free software under the [GNU General Public License v3.0 only](yt-news/LICENSE).
