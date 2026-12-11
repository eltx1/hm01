# Website approval with Google Ad Manager setup

Approving a pending website can also prepare it in a Google Ad Manager network. On the
website page, the Horus administrator picks one of the connected GAM reporting networks
next to **Approve & activate website**. Choosing **Manual approval** keeps the old
one-click approval unchanged.

The selection queues a job (`site_gam_approvals`). The scheduler runs
`gam:process-site-approvals` every minute and retries a failed attempt up to three times.

## Automatic steps

| Step | What happens |
| --- | --- |
| Google user access | Reads `UserService.getCurrentUser`. Administrator is expected; any other role is shown as a warning because Google may refuse the writes. |
| Primary domain in Sites | The registrable domain (for `news.example.com` that is `example.com`) is added to **Sites** if missing and submitted for review when it is `DRAFT` or `REQUIRES_REVIEW`. Google's site review never blocks the setup: Ad Manager inventory, ads and reports do not depend on it. A `DISAPPROVED` site (often left over from an earlier AdSense review of the domain), any other status that is not ready, or a refused add or submission shows **Needs attention** with Google's answer, and every later step still runs. |
| Subdomain | A subdomain is added next to its primary domain and submitted. Google lets subdomains inherit the primary domain's ad serving approval, so if Google refuses the subsite the step shows a warning and setup continues. |
| Parent ad unit | One unit named after the registrable domain under the network root. Subdomains reuse it. |
| `<host>-display` | Every standard Google/IAB banner size plus every positive size the network already uses, with the fluid, out-of-page (interstitial) and native flags. |
| `<host>-video` | Every standard video player size (landscape and vertical) plus the network's player sizes. |
| Ads | Quick Monetize creates the responsive display bundle on the display path and the inline-to-floating video on the video path. |
| Reports | Display reporting binds to the display unit ID, video reporting to the video unit ID, on the same network. |
| Activation | The website moves to Approved, then Active, and Production configuration is published. |

Existing units are reused. Missing sizes and flags are added, and nothing is removed.

## Manual step: URLs

The Ad Manager API exposes no resource for **Inventory → URLs** or its brand type. The
progress panel therefore lists one manual task: add the domain twice in the same
network, once as **Display · Branded** and once as **Video in-stream · Branded**. The
panel offers a copy button, a link to the network and a **Mark as done** button that
records who confirmed it.

## Progress panel

The website page shows each step as Waiting, Running, Done, Needs attention or Failed,
with Google's message on failures. The panel refreshes itself every few seconds while the
job is queued or running and reloads the page once the setup finishes.

When the three attempts are used up the job is **Failed**. While the website is still
pending review, the panel shows **Retry setup**: it queues the job again on the same
network with the same review notes, after the primary domain ads.txt check passes.
Steps that already finished in Google are found and reused, not created twice.

## Post-deploy check

`gam:check-site-approval` runs after a deploy that changes the approval code. For every
enabled reporting network it runs the whole setup as a dry-run (reads only) and prints
the Google user's role, so a missing write permission is visible before the first real
approval.
