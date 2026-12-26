# CR-03 · Reusable newsletters and WordPress articles

**26 December 2026 · YT News 1.0**

The owner wants to design a reusable newsletter template in YOOtheme and include previously published website articles. Keep both capabilities in the 1.0 plan before the integrated release candidate. Alpha 122 remains the last verified build. The implementation choices below are proposed for review.

## What an editor should be able to do

Design a weekly newsletter once. Keep the masthead, introduction area, article layout and footer. Each week, create a new issue, choose an older article for a feature, review the newest posts and edit the introduction. Preview the actual subject, images, text and links before selecting recipients.

| Section in the template | What happens in a new issue |
| --- | --- |
| Masthead and introduction | Preserve the design and allow edits in this issue alone. |
| This week | Fill three article positions with the latest public posts matching the saved category or tag. Let the editor set the count and change the selection. |
| From the archive | Let the editor find an older post by title, date or category, choose it and change the order of handpicked posts. |
| Footer | Retain the editorial design. Keep the sender, consent and unsubscribe controls under the existing newsletter rules. |

The counts and headings are examples. A template can use either selection method, both, or neither.

## Proposed editing experience

1. **Save as newsletter template** saves a named, private, editable design from the newsletter builder. The editor decides which text is permanent and where each issue needs new content. Keep article selection rules and presentation settings together. Exclude subscribers, send approvals, queue state, schedules and issue-specific delivery details.
2. **New newsletter → My templates** starts an independent draft. Keep the simple one-column and two-column starters available. Offer saved templates during guided setup when present. Allow renaming, editing, duplicating and retiring a template independently of its issues.
3. **Articles** offers handpicked posts and a filtered selection of recent posts. Use YOOtheme controls to choose the fields and layout, including linked title, featured image with alt text, date, excerpt and a configurable link to the original article. Support a featured story and repeatable one- or two-column arrangements. Make each field optional where a readable link remains.
4. **Review articles** shows the actual matches, in order, and flags duplicate selections, inaccessible posts, unavailable images or an empty section. Offer replace, reorder or remove. A missing image should leave a readable article. A missing excerpt must never reveal unrelated page layout data or shortcodes.
5. **Refresh articles** is an explicit action on a draft. Show changes before replacing any edited content. Opening a saved issue leaves the editor's choices intact. Changing a template affects future issues only.

## Implementation boundary to qualify

Alpha 122 restricts the newsletter editor to static elements and returns an empty library and source schema. See [NewsletterEditor](../yt-news/includes/class-newsletter-editor.php), [NewsletterLayout](../yt-news/includes/class-newsletter-layout.php) and [NewsletterRenderer](../yt-news/includes/class-newsletter-renderer.php).

Start with a small exercise in the actual YOOtheme Pro 5.0.59 editor. Test [Dynamic Content](https://yootheme.com/docs/wordpress/dynamic-content) with a single selected post and repeated posts. Check which [Layout Library](https://yootheme.com/docs/wordpress/layout-library) operations can be scoped to private newsletter templates. Verify that ordinary website layouts, templates and settings stay untouched. Document any missing controls before deciding whether a newsletter-specific YOOtheme element is necessary. A successful website preview alone does not establish email compatibility.

Limit article selection to publicly accessible, published WordPress posts on this site. Exclude drafts, scheduled, private, trashed, password-protected and access-restricted material even for signed-in administrators. Check eligibility at selection and again before approval. Explain any missing article and allow replacement. Avoid executing arbitrary content filters, HTML embeds, shortcodes and third-party data sources.

Resolve selected posts while preparing the issue. Turn approved fields into validated email elements. Keep a separate editable template and a saved issue revision. Render HTML and plain text from the same reviewed revision. A new post, a template edit or a queue retry must never change which stories recipients get. If a reviewed post becomes unavailable, flag it for review without silently substituting another post. Preserve existing unsubscribe behavior and sender checks.

## Acceptance before RC1

| Check | Evidence needed |
| --- | --- |
| Reuse | Save a template in YOOtheme, leave the editor, reopen it and create two independently editable issues. Change the template and verify both issues stay intact. |
| Article selection | Combine a handpicked older article with recent filtered posts. Check exact order, correct permalinks, images, excerpts, duplicate handling, empty results and restricted posts. |
| Change over time | Publish a new article between issues. The next issue picks it up. Reopening the previous issue preserves its choices. Refreshing a draft requires review before replacing edits. |
| Delivery consistency | Compare preview, HTML, plain text and locally captured copies. Change a post after approval and verify the queue never runs the query again or changes the reviewed selection. |
| Compatibility | Check the licensed editor, desktop and phone email layouts, English and Dutch controls, permissions and existing Alpha 122 drafts. Verify no change to ordinary YOOtheme pages or YT Forms. |
| Lifecycle | Verify independent template retention, deletion and upgrade. Include templates in the reviewed alpha reset inventory if that control is still enabled. |

This extends the authoring work in [DD-03](DD-03-yootheme-authoring-email-rendering-v1.0.md) and [IP-01](IP-01-implementation-plan-v1.0.md). Record the approved authoring changes in the requirements, supported-element list and verification records before claiming completion. The existing renderer and delivery guarantees remain in force. No live mail, deployment or release is part of this proposal.
