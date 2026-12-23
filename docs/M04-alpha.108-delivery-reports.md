# M04 · Alpha 108 · Newsletter delivery reports

23 December 2026 · WordPress plugin 0.1.0-alpha.108

## Find a result

Open **YT News → Reports → Newsletter deliveries**. The first three attempts are visible. Expand **Earlier attempts** to see the rest of the ten most recent attempts. The latest attempt comes first even when it belongs to an older draft. The time shown is the start of the attempt in UTC.

Each result shows the private mailing name, revision and mail method. Choose **Open mailing** in Easy or **Open campaign** in Advanced to see the original result. Choose **View newsletter deliveries** to return to Reports. To check a copy outside the ten most recent attempts, use **Newsletters → Saved mailings** or **Campaigns**. Both show a status alongside copies with recorded attempts.

## Read the result

| Status | Meaning and next step |
| --- | --- |
| Accepted by mail service | The service accepted the message for processing. Check the receiving inbox to confirm arrival. |
| Awaiting a result | An attempt started and a final result has yet to be recorded. Check back later. If the result stays unknown, check the mail log. |
| Outcome uncertain | The handoff may have succeeded. Check the mail log before doing anything that could duplicate delivery. |
| Blocked before sending | The mail setup prevented the attempt. Review the delivery settings. |
| Stopped before sending | The final checks prevented the handoff. Review the approval and current consent. |
| Mail service reported failure | Inspect the mail log to understand the failure. |
| Result unverified | The original association or result could not be verified. No name or link is attributed to that entry. Inspect the mail log. |

One real attempt is allowed per approved mailing, for one explicitly confirmed subscriber. Looking at a result never starts another attempt or releases a hold. Bulk and scheduled delivery remain disabled. Subscriber confirmations, test mail, rehearsals and simulations are outside this report.

## Upgrade and privacy

Install over Alpha 107. The report reads existing records in place, with no migration, tracking pixels, new scheduled tasks or additional delivery log. It does not need the subscriber to remain on the list. The report is restricted to an administrator with both reporting and one-subscriber delivery permissions. A restore hold hides it. Rehearsal filters continue to open their own report.

The history reads a bounded set of delivery records and joins them to the original approvals. It verifies the receipt and result using the same checks as the single-delivery screen. The display name may change when the saved copy is renamed. The name and delivery method come from the saved campaign. Subscriber positions, actor identifiers, addresses from the selection, message content and unsubscribe links are excluded. Administrators should avoid putting personal details in titles or subjects.

## Verification

The packaged ZIP passed 322 checks across 13 targeted groups, including fixture checks. These cover the delivery history, the upgrade from Alpha 107, permissions, damaged records, the one-subscriber limit, reports and related navigation. They are a subset of the full release suite.

The disposable installation used WordPress 7.0, PHP 8.4.27 and MySQL 8.4.13. Chromium 156 covered English and Dutch screens. Reading one record and reading 20 records each required 22 database queries in this fixture. Neither read wrote any data. All mail handoffs used private recorders. No external deliveries were made. See [running the report tests](../tests/editor/README.md#newsletter-delivery-history).

All 108 plugin PHP files passed syntax checks. The Dutch catalog covers 2,034 messages. All 115 packaged files matched the checked sources.

| Test group | Passed |
| --- | ---: |
| `help-browser` | 49 |
| `interface-mode-browser` | 14 |
| `newsletter-approval` | 41 |
| `newsletter-delivery-history` | 13 |
| `newsletter-delivery-reports` | 13 |
| `newsletter-delivery-reports-browser` | 16 |
| `newsletter-flow-browser` | 26 |
| `newsletter-guided` | 19 |
| `newsletter-single` | 17 |
| `newsletter-single-browser` | 16 |
| `newsletter-single-faults` | 12 |
| `rehearsal-reports` | 26 |
| `wp-upgrade` | 60 |
| **Total** | **322** |

Installer SHA-256

`220354f07159a9c82d643e266a42edbbff7ca0491a77dfe93d2d90116c2e05fd`
