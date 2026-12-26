# Alpha 129 · Article review and version 1.0 feature freeze

The owner froze the YT News 1.0 feature set on 26 December 2026. This build completes the planned article refresh and availability checks in [CR-03](CR-03-newsletter-templates-and-posts.md). Remaining work focuses on defects, usability, translations, verification, documentation and packaging. Additional features belong in the backlog for a later version. The freeze leaves [candidate qualification and public release](IP-01-implementation-plan-v1.0.md) as separate decisions.

## Try it on an existing installation

1. Install Alpha 129 over Alpha 128. Keep YT Forms RC2. Reopen any group confirmation screen that was already open.
2. In a private draft, add a post with **Insert an article** in the newsletter builder. For a changing selection, start an issue from a template with a recent article group. Save the draft and close the editor.
3. Edit the excerpt of the selected test post or publish a newer matching post. Open **Preview email → Refresh articles**. Compare the saved and proposed sections. **Cancel** returns to the unchanged draft.
4. Choose **Apply article changes** only after reviewing the differences. This creates a draft revision. Check the HTML and plain text before preparing a new mailing. Existing mailings and other issues stay unchanged. No message is sent by the refresh.

The button appears on drafts with article sections inserted from Alpha 129 onward. Earlier versions stored ordinary content and links without post identities. Check those links manually, or reinsert the articles once to use the new checks. A template with recent or handpicked selection rules creates linked sections when you start a new issue. A static copy of a layout keeps the content as saved until you explicitly refresh it.

## What changes during refresh

Each changed article section is rebuilt as a whole. That includes manual changes to the text, headings, buttons, images or formatting within that section. Put an introduction or other copy you want to keep in a separate section. Source sections that have no changes keep your edits. Handpicked posts retain their selection and order. A recent group uses its original count, category and tag. Resolve duplicate articles before refreshing.

If the draft or proposed content changes after review, open the review again. If a previously selected post is no longer public, remove or replace its section. A post with a changed public permalink can be refreshed. Review the new link, apply the update and prepare a new mailing.

## Approval and delivery

Preparation and new approvals check the selected posts against the site's public visibility rules and the saved permalinks. The optional membership integration can deny a post through `yt_news_article_public`. Site-specific access restrictions still need to be tested on that installation. These checks cover the references created by YT News. Ordinary links and edits made directly to link fields need editorial review.

After approval, the queue uses the saved HTML and text. It never replaces stories on its own. If an article must be withdrawn after approval, pause or cancel the remaining delivery. A later edit to a draft cannot withdraw a message already handed to the mail service.

## Compatibility

No table migration is needed. Earlier mailings remain readable. Mailings created with tracked article references require Alpha 129 or later. Preserve a matching backup before any downgrade. The alpha cleanup tools are still available in this test build and must remain disabled in release builds.
