# Install the Sahdev Connector

The connector is a WHMCS addon. It gathers ticket context in WHMCS and runs the AI on Sahdev Cloud.

## Before you start

- WHMCS 8.x, PHP 7.4 or later.
- Outbound HTTPS from your WHMCS server to Sahdev Cloud.
- A Sahdev Cloud account, and an admin login for your WHMCS.

## 1. Get your license

1. Sign in to the Sahdev portal and open **Licenses**.
2. Create a license for your WHMCS domain, for example `billing.example.com`. If your license came with an order, use that one.
3. Copy the **license key** and the **license secret**. The secret is shown only once. If you lose it, use **Rotate secret** to get a new one.

## 2. Upload the addon

1. Download `sahdevcloud-<version>.zip` from the **Connector setup** page in the portal.
2. Extract it. It holds a `modules` folder and two text files.
3. Upload the `modules` folder into your WHMCS root, so that this file exists: `<whmcs>/modules/addons/sahdevcloud/sahdevcloud.php`.

## 3. Activate it in WHMCS

1. Go to **System Settings > Addon Modules**.
2. If **Sahdev AI Intelligence** (version 5) is active, deactivate it first. The two cannot be active together. Your version 5 data stays, and the connector copies it into its own tables when you first activate it.
3. Find **Sahdev Cloud Connector** and click **Activate**.
4. Click **Configure**, tick the admin roles that may use it, and save.

## 4. Connect to Sahdev Cloud

1. Open **Addons > Sahdev Cloud Connector**, then its **Sahdev Cloud** page. Its address ends in `addonmodules.php?module=sahdevcloud&action=sahdev_cloud`.
2. Enter the **Sahdev Cloud URL**, **License key** and **License secret**. The portal's **Connector setup** page shows the URL and the key.
3. Click **Save & activate**, then **Test connection**.
4. **AI processing** now shows **On**.

## 5. Try it

Open a support ticket in the WHMCS admin area and run an analysis from the Sahdev panel. AI use is charged to your Sahdev balance, so add funds first if it is empty.

## Recommended: a ticket status for AI handovers

WHMCS sets a ticket to **Answered** after any staff reply, also one sent by Autopilot. Give handovers their own status, so staff see them:

1. In WHMCS, open **System Settings > Support Ticket Statuses** and add a status, for example `Escalated`.
2. Tick the options that include it in **Active Tickets** and **Awaiting Reply**. Leave auto close off.
3. Open **Addons > Sahdev Cloud Connector > Autopilot** and choose it in box 1, **The AI cannot solve it: your team must act**. Save.

Without this, a live handover goes to **Customer-Reply**. To review ordinary AI replies too, add a second status, for example `AI Review`, and choose it in box 2, **The AI answered the customer**. After the check, set the ticket to Answered. Otherwise leave box 2 on Answered.

In live mode the customer already has the reply when you review it. To review it first, turn on **Draft Mode**: drafts wait in `Reply-Drafting`.

You can also change both in the Sahdev Cloud portal, under **Ticket AI > Autopilot**.

## Optional: a dedicated cron

Background work runs with the normal WHMCS cron (`crons/cron.php`), so you do not need another line. Only if that cron runs too rarely for you, add this line to the server's crontab with your own paths:

```
*/5 * * * * /usr/bin/php -q /path/to/whmcs/modules/addons/sahdevcloud/cron/sahdev-cron.php >/dev/null 2>&1
```

If both run, the second one skips the tickets while the first is still working on them.

**Moved from the old Sahdev addon?** Delete its line, `modules/addons/sahdev/cron/sahdev-cron.php`, from the crontab. It keeps running after you deactivate the old addon, and the two addons do not know about each other's replies. Keep the WHMCS `crons/cron.php` line.

## Optional: sell Sahdev Chat to your clients

Each client gets their own Sahdev Chat workspace. Their AI use is paid from your Sahdev balance, up to the monthly cap you set, and you charge them your own price in WHMCS.

1. Ask Sahdev to allow reselling for your workspace. Then, in the portal, open **Sahdev Chat > Reselling** and press **Make a key**. Copy the key id (`rsk_...`) and the secret; the secret is shown once.
2. In WHMCS: **System Settings > Servers > Add New Server**. Module: **Sahdev Chat**. Hostname: leave blank (or `sahdev.app`). Username: the key id. Password: the secret. Press **Test Connection**, then **Save Changes**.
3. **System Settings > Products/Services > Create a New Product** (type Other). On **Module Settings**, choose **Sahdev Chat**, set **Monthly cap (USD)**, and pick when to set it up. Set your price on **Pricing**.
4. When an order is set up, the client sees **Open Sahdev Chat** and this month's AI use on the service page. The admin service page shows the workspace and the usage against the cap.

The addon puts the module in `modules/servers/sahdevchat/`. If WHMCS cannot write there, upload that folder from the zip. Terminate erases the client's chats and logins on Sahdev Cloud for good.

## Update to a new version

1. Back up the WHMCS database and `modules/addons/sahdevcloud`.
2. Upload the `modules` folder from the new zip over the old one. Do not deactivate the addon.
3. Open any Sahdev page in the WHMCS admin area. This applies the database changes.

## If something does not work

- **This WHMCS domain is not allowed for your Sahdev license:** add the domain in the portal under **Licenses**.
- **Test connection fails:** check that the Cloud URL starts with `https://`, and that your server's firewall allows outbound HTTPS.
- **The key or secret is refused:** use **Rotate secret** in the portal, paste the new secret, and click **Save & activate** again.
- **The addon is not in the Addon Modules list:** the folder is in the wrong place. Compare its path with step 2.

`RELEASE-NOTES.md` in the zip explains what runs where and how to move from version 5.
