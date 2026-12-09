# A WordPress plugin for MCT for embedding lead forms.

## Installation

#### 1. Go to project root folder
Simply run `cd /projects/{project name}`

#### 2.
Simply run `composer require "pvtl/mct-lead-form": "^1.1"`.

#### 3. copy & rename .env file
Simply run `cp .env.example .env`

#### 4. Edit .env file and paste code below, replace values
```
# MCT Lead Form
MCT_API_HOST='{API HOST URL}'
MCT_API_TOKEN='{API TOKEN}'
MCT_API_BUSINESS_ID={API BUSINESS ID}
MCT_LEAD_FORM_REDIRECT='{WP SLUG THANK YOU PAGE}' ///valuation-thank-you/
```
#### 5. Edit .env file and paste code below, replace values (@sinc 1.3.7)
5.1 Run `cd /projects/{project name}/web/app`
5.2 Run `mkdir mct-lead-form-logs` to create new folder for mct logs

---

## Form templates can be overriden in the theme level
You can copy templates folder and paste it into `themes/{theme name}/mct/`. If `mct` folder is missing you need to create one.

---

## Multistep Form
You can copy multisteps form implementation from `https://github.com/pvtl/buyyourcar.git`.

**Important Notes:**
If ever you are implementing multistep form you need to include the script to the main script.
Or if you are having issue with mainmultistep.js file not updating, kindly copy gulp.js line 120 - 139 adjust the code accordingly.

---

## When HQ is unavailable (@since 1.7.2)
If HQ does not answer (connection error or timeout), answers with a 5xx or a 429, or answers with something that is not JSON, the plugin holds the submission instead of failing it. The visitor gets the normal form flow (step 1, step 2, thank-you page) and the lead is sent to HQ once HQ answers again. Other 4xx answers (422, 401, ...) are passed on as before.

- Each held lead is one `wp_options` row named `mct_lead_form_held_{hold id}` (autoload off). Its step 2 payload is a second row named `mct_lead_form_held_step2_{hold id}`. No table is added.
- The hold id is 13 digits starting with 9. The browser gets it in place of the HQ lead id, and it is never sent to HQ.
- A WP-Cron event (`mct_lead_form_resend_held`, every 5 minutes) re-sends the held leads, oldest first: step 1 as `POST leads`, then step 2 as `PATCH leads/{HQ lead id}`. A run stops at the first lead HQ is still unavailable for. WP-Cron must be running on the site (or `wp cron event run --due-now` from a server cron).
- A held lead HQ refuses with a 4xx, or that is still held after 7 days, is marked as failed and kept. A lead whose step 1 was re-sent but whose step 2 never arrived is removed after 24 hours.
- Held, re-sent and failed events are written to the logs in `web/app/mct-lead-form-logs`.
- Requests to HQ time out after 5 seconds to connect and 30 seconds in total.

WP-CLI:
```bash
wp mct-lead-form held                         # counts only, no lead data
wp mct-lead-form held --details               # one line per record: ids, state, attempts, last error
wp mct-lead-form resend-held                  # run the re-send now
wp mct-lead-form resend-held --retry-failed   # also retry the records marked as failed
```

---

## Upgrading

#### 1. Update version number
Update the version number of this plugin from `mct-lead-form.php`.

#### 2. Push your updates
##### Make sure you build assets if you made changes to the js
```bash
yarn production
```

#### 3. Create version tag
Create a new tag here `https://github.com/pvtl/mct-lead-form/releases/new`.

#### 4. Update version number from the wordpress site
The `composer.json` should use the new version number of this plugin.
Run `composer update pvtl/mct-lead-form` then push your composer lock file.