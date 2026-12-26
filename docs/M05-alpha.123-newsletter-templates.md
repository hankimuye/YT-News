# Alpha 123 · Reusable newsletters and WordPress articles

Install over Alpha 122. The existing YT Forms candidate needs no update. This is the first implementation of [CR-03](CR-03-newsletter-templates-and-posts.md). Use a test installation with delivery disabled.

## Make a weekly newsletter

1. Under **YT News → Newsletters**, create or open a draft in YOOtheme. Make the masthead and introduction one section and the footer another. Save the draft and return to the newsletter list.
2. Beside that draft, choose **Save as template** (*Opslaan als sjabloon*). Name it *Weekly edition*. Every section of the base design is copied, including example text. Remove any sample stories you do not want repeated.
3. Choose **Add article group**. Position the group before the footer. Select **Recent posts** and choose a category, a tag or both. Select the number of posts, one or two columns, and whether to include a featured image, publication date, excerpt and button.
4. Add another group at the same position, choose **Handpicked articles** and give it the heading *From the archives*. Search for an older post by title. Add it and use the arrow controls to adjust the reading order. Every article title links to the original post.
5. Choose **Save template**. Under **My templates** (*Mijn sjablonen*), choose **Use template**. Review the current selection. Changes here apply to the next issue only. If you change a group, choose **Review articles** again.
6. Enter a draft title and choose **Create and open draft**. Edit the new, private issue in YOOtheme. Save and reopen it. Check the email preview, plain text, links, sender and unsubscribe controls before choosing recipients.

## What stays in the design

The template stores the base layout, article positions and selection settings. Handpicked choices retain their order. Recent posts are resolved when the next issue is prepared. New issues always start with their own sender profile, review and delivery state. Updating or deleting the template leaves existing issues alone.

To revise the design, choose **Edit template → Change the design in YOOtheme → Open a copy of the layout**. Save that copy as a draft. Return to the template, pick the revised draft under **Replace the base layout when saving**, check section positions and save. Choose **Save as a new template** to duplicate the current template with separate settings. Check the design when switching themes or builder versions.

## Scope of this alpha

- The private template collection appears under **YT News → Newsletters**. Article selection and review happen in YT News. Editing the layout and the resulting issue happens in YOOtheme. The shared website layout library stays untouched. This build does not enable arbitrary YOOtheme Dynamic Content, website layout imports or custom post types.
- Use up to 32 templates per site, six article groups per template and ten posts per group, within the existing email layout and image limits. Category and tag filters use exact terms. A duplicate across groups requires a new selection.
- Only public published WordPress posts with eligible HTTPS links on this site are offered. Check membership restrictions separately. Integrations can veto a post using the two-argument filter `yt_news_article_public`. Private, scheduled, password-protected and draft posts are excluded.
- When a usable featured image is missing, review shows the article without it. Provide a WordPress excerpt for pages designed in a builder. The fallback reads plain text or a simple opening paragraph and never renders the page, executes shortcodes or evaluates dynamic queries in the email.
- The reviewed selection is checked again when creating the issue. Article content then becomes ordinary editable elements. Verify the original pages are still public before delivery. This build does not automatically monitor later visibility changes or refresh an existing draft in place.
- The full alpha reset includes saved newsletter templates. Deleting a single template leaves its issued drafts intact. The optional form integration, subscriber records and delivery queue are independent of template creation.

## Native integration check

Source inspection of the supplied YOOtheme Pro 5.0.59 package showed that the builder library reads and writes shared theme storage. Its post query and field mapping controls operate in the site builder. The existing newsletter context intentionally restricts its schema. Alpha 123 therefore prepares ordinary headline, text, image, button, row and column elements for the native editor. No theme files or credentials are included.

For acceptance in the licensed builder, save an issue from the template, publish another test article, start a second issue and reopen the first. Check that the first issue remains unchanged, the second offers the newer post and neither alters a website layout. Check one- and two-column issues and a missing image on desktop and phone.

## Isolated verification

The [26 December 2026 run](https://github.com/hankimuye/YT-News/actions/runs/51919694652) passed all 612 WordPress checks. There were 277 in the fresh pair, 275 in the upgrade pair and 60 separate lifecycle checks. Tests used WordPress 7.0, PHP 8.3.6 and MySQL 8.0.46 with an editor compatibility stub. All 152 PHP files across the two plugins passed syntax checks. No external email or real subscriber data was used.

Two successive issues from the same template retained their own titles and content. Changing the post selection invalidated an older review. Private, draft and password-protected posts were excluded. The tests checked the title search, membership veto, featured image with alt text, mixed manual and recent articles, short and long excerpts, links, plain text, HTML, duplicate submissions, template deletion and rollback of a failed full reset. Chrome exercised the captured forms at 320, 402, 768 and 1200 pixels. Separate local recorders handled the 1,000-recipient simulation.

The verified installer contains 136 files. Its SHA-256 is `6091f007146dad1f37edeb9bec5bd095b7d7fe39d34e0a4ffa41f6079bd95d49`.
