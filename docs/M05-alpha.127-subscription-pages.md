# Design subscription pages in YOOtheme

Alpha 127 lets you design the web pages people see after following a newsletter link. You can start with one page and leave the other four as they are. Existing links, consent notices and subscriber records carry over. Installing this update sends no mail.

## Start with the confirmation result

1. Install YT News Alpha 127 over Alpha 126. Leave the existing YT Forms RC2 signup form in place. If the builder was already open, close it and reopen it.
2. Open **YOOtheme → Templates → New Template**. Give the template a name such as *Weekly newsletter welcome*. In **Page**, find the **YT News** group and choose **Subscription confirmed**. Save.
3. Edit the new template and choose **New Layout**. Add a section with a small container. Add a local logo or a short welcome above the result.
4. Insert **YT News Subscription** once in a visible column. The example in the editor is safe to preview. Choose a panel, heading size and button style. Choose **No card** if you prefer the message directly on the section background.
5. Beneath the result, add a button linking to your homepage or a grid of recent articles from the site. Save the layout and the template.
6. For a live check, use a fresh signup with an inbox you control. Follow the confirmation email and explicitly confirm. You should see your new design, the subscription result and the private unsubscribe link. A previously confirmed address will not receive a new confirmation simply because you changed a template.

## Which template appears?

| Page selection in YOOtheme | When YT News uses it |
| --- | --- |
| Confirm subscription | The visitor opens a confirmation link and reviews the current notice. |
| Subscription confirmed | YT News successfully records the visitor's confirmation. |
| Unsubscribe | The visitor reviews the available withdrawal choices. |
| Unsubscription confirmed | YT News has processed the withdrawal. The message reflects the scope the visitor chose. |
| Invalid or expired link | A confirmation or withdrawal cannot be completed, including an expired or previously consumed confirmation. |

These assignments apply across mailing lists. The protected element supplies the actual list information, translated notice, actions, result and help links for the current state. The subscription and withdrawal review pages also handle manual code entry when needed. Opening a link alone does not grant consent or remove anyone.

## Layout support and fallback

Use sections, rows, columns, headings, text, buttons, local images, dividers, lists, grids and panels. Keep the protected element visible at every breakpoint. Use local images and links with absolute HTTPS paths or paths from the site root. The private page loads the installed theme stylesheet. Add any desired branding within the layout itself. The theme's global header, footer, analytics and interactive scripts are omitted.

The first version supports server-rendered elements. Custom CSS, embedded HTML, videos, slideshows, third-party widgets and additional forms can cause fallback. Remote images and external link destinations are filtered out. Animation, icons that require JavaScript, responsive image variants and advanced effects can look different from the editor.

YT News uses its built-in page if no active template matches, the element is missing or repeated, the markup is unsafe, or the theme or PHP DOM extension is unavailable. Try a single section and a single **YT News Subscription** element before adding more content. To revert an assignment, choose **Disable template** in YOOtheme. The next enabled template for that state takes precedence if one exists.

The private links and action fields are inserted after layout rendering. The sample controls in YOOtheme cannot change a subscription. Administrative withdrawal on a subscriber's behalf and test-only consent pages keep their existing standalone designs.
