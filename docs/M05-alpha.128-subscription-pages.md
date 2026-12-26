# Design and test a subscription page

Install Alpha 128 over Alpha 127 and reopen YOOtheme. Keep YT Forms RC2 and your signup form in place. Installing the update does not trigger a confirmation email. Existing designs still apply.

## Start with Subscription confirmed

1. Open **YOOtheme → Templates** and edit the template assigned to **Subscription confirmed**. If this is your first one, use **New Template**, give it a name and choose **YT News → Subscription confirmed** under **Page**. Save and open its layout.
2. Add a section, a heading and one **YT News Subscription** element. Keep that element and its column, row and section visible on all screen sizes. YT News inserts the result, unsubscribe link and help links here.
3. Choose the panel and button style. Try a local logo or a section background and a link back to the homepage. Save the layout and the template, then reopen it.
4. To check the actual result, sign up with a fresh address you control, open the email and confirm. Check the result and the link to the unsubscribe choices on your phone. The preview uses examples and cannot subscribe or unsubscribe anyone.

The same editor works for all [five page assignments](M05-alpha.127-subscription-pages.md#which-template-appears). Each assignment applies across lists. You can leave any page on its built-in design. To return to that design, disable all templates assigned to that page.

## If the preview shows a warning

The editor explains when the layout would leave visitors without usable controls. Check the following while designing.

- Keep exactly one **YT News Subscription** element. Remove duplicates, including copies intended for different screen sizes.
- Use a separate grid for dynamic articles. Leave the subscription element and its parent containers free of dynamic sources.
- Use static sections, text, buttons and local images. Remove extra forms, embedded HTML, video backgrounds and custom CSS. Simplify deeply nested rows.

The warning disappears when you resolve the layout problem. Visitors see the standard page if the layout cannot be used. The preview checks the layout structure. Additional checks still apply to the rendered page, theme stylesheet and server configuration.

## Local pictures and backgrounds

Use a web-sized JPG, PNG, GIF, WebP or AVIF from the site's media library. Local images under `/images` and the parent theme are also supported for backgrounds. The private page can display the local fallback image when YOOtheme generates both WebP and AVIF sources. It can use the original upload for section backgrounds without running lazy loading scripts. Remote assets, custom background CSS and interactive effects can be omitted. Check contrast and cropping at phone width.
