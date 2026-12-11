# Google Business Profile API: application pack (3-08)

For the Gocha client. Prepared 2026-12-11 from Google's public documentation, checked that day. **This is a pack for you to submit. We have not submitted anything, contacted Google or created any account.** Google decides whether to approve the request and how long that takes. We cannot promise either.

Placeholders look like `[THIS]`. Replace them before you submit.

## 1. What this is, in plain words

Gocha already builds a business owner's listing without Google. It reads the owner's own website (3-04), reads menu or price-list photos and PDFs with AI (3-05), lets the owner add their own photos (3-07), and the owner reviews everything before it is published (3-06). See `docs/design/website-reader.md`, `docs/design/business-extraction.md` and `docs/design/business-photos.md`.

The Google Business Profile (GBP) APIs would add one more starting point. An owner who already manages their business on Google taps "Import from Google", signs in with Google, picks their business, and gets name, category, hours, phone, address and description as a **draft** to review. Nothing is published until they approve it.

Google does not give these APIs to everyone. A project starts with a quota of **0 requests per minute**, so every call fails. You ask for access with a form. Google reviews it and emails you. If they approve, the quota becomes **300 requests per minute**. You can see it in the Google Cloud Console under the quotas of the Business Profile APIs: 0 means not approved yet, 300 means approved. ([Prerequisites](https://developers.google.com/my-business/content/prereqs))

### What Google requires before you apply

From [Prerequisites](https://developers.google.com/my-business/content/prereqs):

1. **A Google Business Profile that is verified and has been active for 60 days or more.** It can be the applicant's own office or headquarters. For Gocha this means a profile for the Gocha company itself. If you do not have one yet, create and verify it now: the 60 days only start once it is verified.
2. **A website that represents the business on that profile.** Put the official website on the profile, and keep the profile complete and up to date (Google says this helps the review).
3. **A Google Cloud project**, and its **project number** (Cloud Console, project Dashboard, "Project info" card). The form asks for it.
4. **An email address that is listed as an owner or manager on that Business Profile.** Submit the form signed in with that address.
5. Google's list also says "Create an Organization account" ([GBP help](https://support.google.com/business/answer/7663063)). It is not clear whether this is needed for basic access; creating it does no harm.

### The request

Form: [GBP API contact form](https://support.google.com/business/contact/api_default). Choose **"Application for Basic API Access"** in the drop-down and fill in what it asks. Google sends a follow-up email after the review. If rejected, check the requirements above and apply again. Google publishes **no review time**.

## 2. Form answers (copy-ready)

We could not open the form itself (it needs a signed-in Google account), so the field names below are our best guess. Use the block that matches each question.

**Company / business name**
```
[CLIENT LEGAL COMPANY NAME], operating the Gocha app (gocha.ai)
```

**Contact email** (must be an owner or manager on the Gocha Business Profile)
```
[OWNER-OR-MANAGER EMAIL ON THE GOCHA BUSINESS PROFILE]
```

**Website**
```
https://gocha.ai
```

**Google Cloud project number**
```
[PROJECT NUMBER FROM CLOUD CONSOLE DASHBOARD]
```

**Business Profile of the applicant** (if asked for a link)
```
[GOOGLE MAPS LINK TO THE VERIFIED GOCHA BUSINESS PROFILE]
```

**Company and product description**
```
Gocha is a messaging app for iOS, Android and the web (app.gocha.ai). Besides
personal and group chat, it lets local businesses create a listing so customers
can find them, message them and place orders or reservations in chat.

A business owner creates their own listing in the app. Today we help them start
from their own website and from menu or price-list files they upload. The owner
reviews and edits every field before the listing is submitted, and our team
approves listings before they go public.
```

**Use case: what will you do with the API?**
```
One feature only: "Import from Google Business Profile" for business owners.

A business owner who manages their own Google Business Profile can choose to
import their own basic business information into their Gocha listing as a
starting draft. The owner signs in with their own Google account (OAuth 2.0,
scope business.manage), picks one of the locations they manage, and we read:
business name, primary category, phone number, storefront address, regular
opening hours and the profile description.

These values are shown to the owner as a draft. The owner reviews and edits
each field and only the values they approve are saved to their Gocha listing.
The import runs once, when the owner taps the button. There is no background
sync.

What we do NOT do:
- We never write to Business Profile: no edits, no posts, no review replies,
  no Q&A, no listing creation, no verification requests.
- We do not read or import reviews, ratings, customer photos or any photos.
- We do not access profiles the signed-in user does not own or manage.
- We do not use the GoogleLocations endpoint, lead generation or analytics.
- Agencies and other third parties get no access to our project.
```

**Why Gocha needs it**
```
Small business owners abandon sign-up when they have to retype information they
already maintain on Google. Importing their own verified details, with their
consent, gives them an accurate starting point and keeps their Gocha listing
consistent with their Google Business Profile. Without the API we would have to
ask owners to copy the information by hand.
```

**Which APIs**
```
- My Business Account Management API: accounts.list, to list the accounts the
  signed-in owner manages.
- My Business Business Information API: accounts.locations.list and
  locations.get, read only, with a readMask limited to
  title, categories, phoneNumbers, storefrontAddress, regularHours, profile,
  metadata (for the place ID).
No other Business Profile API is called.
```

**Expected volume**
```
Low. One import is a few read calls (list accounts, list locations, read one
location). We expect [N] imports per month at launch, well under the default
quota.
```

**How data is handled** (short form; section 3 is the full statement)
```
- Read only, on the owner's request, with the owner's OAuth consent.
- We request online access only and do not store refresh tokens. The access
  token is used for the import and then discarded.
- The raw API response is never stored. The values are held as a draft for the
  owner to review, encrypted at rest, and deleted when the owner approves or
  discards it, and in any case within 30 days.
- No Business Profile data is sold, shared with third parties, used for
  advertising, or sent to AI models.
- The owner can revoke access at any time from their Google Account, and can
  delete the imported values or their whole Gocha listing at any time.
- Our privacy policy (https://gocha.ai/privacy) describes this use.
```

## 3. Data handling statement

What Gocha commits to, and how it fits Google's rules.

| Topic | Gocha's rule |
|---|---|
| Purpose | Only to prefill the signed-in owner's own Gocha listing, on their request. |
| Access | OAuth as the business owner. Only locations Google returns for that user. Read only. |
| Tokens | Online access only (no refresh token). The access token lives for the import request and is not saved. |
| Raw responses | Never stored, never logged. Only the mapped draft fields are kept. |
| Draft retention | Same as the 3-05 draft: deleted on approve or discard, and by the daily `gocha:business-drafts-prune` job. For Google drafts we will use a shorter window (7 days proposed), always under Google's 30-day limit. |
| After approval | The values the owner approved become their listing, which they can edit or delete at any time. Account and listing deletion remove them. |
| Google IDs | Only the place ID (`metadata.placeId`), which the listing already requires for addresses and which Google allows to be stored indefinitely ([Places policies](https://developers.google.com/maps/documentation/places/web-service/policies)). |
| Reviews, ratings, photos | Never requested. This matches the plan: stop storing Google reviews (done) and never import Google-hosted photos (3-07 refuses Google photo hosts). |
| Sharing | No sale, no transfer, no advertising use, no AI processing of Google data. |
| Revocation | The owner revokes in their Google Account; nothing at Gocha keeps working on their behalf because no refresh token is held. |
| Security | HTTPS only. The Google draft fields are stored encrypted (Laravel encrypted cast; today's 3-05 drafts are not, so this is part of the build in section 5). Secrets in Infisical, OAuth client secret never in the app bundle. Gocha tells Google at once if it learns of misuse of its credentials (required by the policies). |
| Demo | Google can ask for a demo account within 7 days of a request. The review login (`GOCHA_REVIEW_LOGIN_*`) or a dedicated test business account can serve. |

Rules this must follow: [Business Profile APIs policies](https://developers.google.com/my-business/content/policies), the [Business Profile API terms](https://developers.google.com/my-business/content/terms) (which bring in the [Google APIs Terms of Service](https://developers.google.com/terms) and the [Business Profile Additional Terms](https://support.google.com/business/answer/9292476)), and the [Google API Services User Data Policy](https://developers.google.com/terms/api-services-user-data-policy).

### Terms that conflict, or may conflict, with how Gocha stores data

1. **The 30-day content storage rule (most important).** The GBP policies say content from the APIs may not be stored "for use outside of your Business Profile project", except limited amounts to improve performance, stored "temporarily for no more than 30 calendar days", securely, and not "manipulated or aggregated". Gocha's whole point is to put the owner's details into their Gocha listing permanently. Our position: once the owner reviews, edits and approves a value, it is information the owner chose to enter into Gocha about their own business, not cached Google content. **Google's text has no such exception**, so this is a judgement call. What we do about it: we say it openly in the application (the use-case text above), keep the draft under 30 days, and ask the client's lawyer to read the policy. If Google or the lawyer disagree, the feature can still show live values for the owner to retype, but that defeats most of its purpose.
2. **"Not manipulated".** Mapping Google's category to a Gocha category and Google's hours format to ours is a transformation. We think a format change for the owner's own draft is fine, but it is not confirmed.
3. **Existing Maps-link import (not GBP, already in the app).** `POST /businesses/import-google` uses the Places API to prefill name, address, website, category and description, which the owner then saves into their listing. The Places policies say not to "copy and save business names, addresses, or user reviews", and only the place ID may be stored indefinitely. Reviews and photos were already removed; the saved name and address rest on the same owner-confirmation argument as point 1. Worth the lawyer's look too. Out of scope for 3-08; flagged only.
4. **Least-privilege scope.** Google asks apps to request the narrowest scope. The Business Profile APIs offer only `business.manage`, which also allows changes. There is no read-only scope. Our answer is the commitment above (read only) and a readMask limited to the fields we use.

## 4. What the client must do, step by step

**Who:** one named person in your team owns this, for example the founder or operations lead: `[NAME, ROLE]`. They own the Google account, the Cloud project and the replies from Google. We can help draft replies but cannot act for you.

1. **Pick the Google account.** Use a company account on your own domain (for example a Google Workspace address on gocha.ai), not a personal Gmail and not a developer's account. It must be an owner or manager of the Gocha Business Profile. If it is a Workspace account, make sure Google Business Profile is turned on for your organisation, or the APIs answer 403 ([Basic setup](https://developers.google.com/my-business/content/basic-setup)).
2. **Business Profile for Gocha.** Make sure the company has a Business Profile that is verified, complete, has https://gocha.ai as its website, and has been verified for 60+ days. If not, start this first; it sets the earliest possible date.
3. **Google Cloud project.** In the [Cloud Console](https://console.cloud.google.com/), create a project (suggested name "Gocha Business Profile") or reuse your Gocha project. Add a second owner from your team so access is never lost. Billing may be asked for when enabling APIs.
4. **Submit the access form** (section 1) with the answers in section 2. Keep the confirmation email.
5. **Wait for Google's email.** Check the quota page now and then: 300 QPM means approved.
6. **After approval, enable the APIs.** Google's setup page lists seven Business Profile APIs. We only need **My Business Account Management API** and **My Business Business Information API**. Enable those two unless Google tells you otherwise.
7. **OAuth consent screen** (Cloud Console, Google Auth Platform):
   - User type **External**. App name "Gocha", Gocha logo, user support email `support@gocha.ai`, developer contact email `[OWNER EMAIL]`.
   - Home page `https://gocha.ai`, privacy policy `https://gocha.ai/privacy`, terms `https://gocha.ai/terms`. Google requires the home page to be public, to describe the app and link to the privacy policy, and the privacy policy to be on the same domain ([sensitive scope verification](https://developers.google.com/identity/protocols/oauth2/production-readiness/sensitive-scope-verification)).
   - Authorised domain `gocha.ai`. **Verify the domain in [Google Search Console](https://search.google.com/search-console/about)** with an account that is Owner or Editor on the Cloud project.
   - Scope: `https://www.googleapis.com/auth/business.manage` only.
   - **Update the privacy policy first** (your lawyer): it must say Gocha accesses the owner's Business Profile information when they choose to import it, what fields, why, how long it is kept, that it is not sold or shared, and how to revoke. Google's User Data Policy requires this before verification.
8. **Verification of the consent screen.** Google may need to review the app before any outside user can sign in. Google's page says sensitive-scope verification "can take up to 10 days". It is not confirmed whether `business.manage` counts as sensitive: one developer reports it shows as non-sensitive in the console. Whatever the console shows, follow it. Google often asks for a short screen recording of the sign-in and import; we will provide the build for it.
9. **OAuth client.** We tell you the redirect address when we build (planned: `https://app.gocha.ai/...`); you create a **Web application** OAuth client with it and store the client ID and secret in Infisical (project `gocha`), never in email or chat.

## 5. What we build, only after approval

Nothing is built before Google approves. Then:

- **OAuth flow** on the server: web server flow with `state` and PKCE, online access, scope `business.manage`, done in the system browser on iOS and Android (Google does not allow sign-in inside embedded web views) and returning to the app.
- **Import into the 3-05 draft**: list accounts and locations, read one location with the limited readMask, map fields to the existing draft format with a new source `google_business_profile`, run the same `DraftValidator`, no AI call, raw response discarded, draft stored encrypted with a 7-day retention.
- **3-06 review screen**: an "Import from Google Business Profile" button and a location picker; imported fields carry the same "AI draft"-style marker and are approved through `BusinessDraftApplier::apply` like every other draft.
- Tests for the mapping and the access rules, privacy text, docs.

**Estimate: 6 to 8 working days**, after approval and once the OAuth client exists. Google's consent-screen verification can add waiting time on top that we cannot shorten.

## 6. Risks

- **Rejection.** Google can refuse, for example if the Gocha profile is younger than 60 days, incomplete, or the website does not match. You can fix and reapply. We cannot influence the decision.
- **Timing is out of our hands.** Google publishes no review time for API access, and consent-screen verification adds more. Plan as if it takes weeks, and never tell businesses a date.
- **Policy limits (section 3).** The 30-day storage rule may be read against Gocha keeping imported values. If so, the feature shrinks to "show and retype" or is dropped.
- **Access can be removed later.** Google can review usage at any time and disable a project, without warning for severe violations. Notices go to the email on the Business Profile account, so that inbox must be watched.
- **Workspace and owner limits.** Some owners' organisations block outside apps, or the owner is only a manager of some locations; the import then shows nothing for them.
- **Not a replacement.** The website reader and menu upload remain the main path. Google import is a convenience for owners who already manage a profile. No catalog, prices or photos come from Google.

## 7. What we could not confirm

- The exact fields of the "Application for Basic API Access" form (it needs a signed-in account). Section 2 covers the information Google's page says to provide.
- The review time for API access: Google does not publish one.
- Whether `business.manage` is treated as a sensitive scope (Google's scope list does not mark it; one forum report says the console shows it as non-sensitive).
- Whether the "Organization account" step is required for basic access.
- Whether enabling only two of the seven listed APIs is enough (it should be for read calls; Google's page does not say).
- How Google would read the 30-day storage rule for values the owner approves into their own listing.
- That https://gocha.ai and https://gocha.ai/privacy load publicly with the right content: we could not reach them from our environment on 2026-12-11. Check both in a browser before configuring the consent screen.

Sources (all fetched 2026-12-11): [Prerequisites](https://developers.google.com/my-business/content/prereqs), [Basic setup](https://developers.google.com/my-business/content/basic-setup), [Implement OAuth](https://developers.google.com/my-business/content/implement-oauth), [Business Profile APIs policies](https://developers.google.com/my-business/content/policies), [Business Profile API terms](https://developers.google.com/my-business/content/terms), [accounts.locations (Business Information API)](https://developers.google.com/my-business/reference/businessinformation/rest/v1/accounts.locations), [accounts.list (Account Management API)](https://developers.google.com/my-business/reference/accountmanagement/rest/v1/accounts/list), [OAuth scopes list](https://developers.google.com/identity/protocols/oauth2/scopes), [Sensitive scope verification](https://developers.google.com/identity/protocols/oauth2/production-readiness/sensitive-scope-verification), [Google API Services User Data Policy](https://developers.google.com/terms/api-services-user-data-policy), [Places API policies](https://developers.google.com/maps/documentation/places/web-service/policies), [forum report on business.manage classification](https://discuss.google.dev/t/oauth-business-manage-shown-as-non-sensitive-in-auth-platform-but-backend-blocks-all-external-users-with-error-403-access-denied-no-submit-for-verification-path-exists/384175).
