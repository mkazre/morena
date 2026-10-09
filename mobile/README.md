# Morena mobile app (Expo / React Native)

The staff app for agents and managers on the road. It talks to the same Laravel API as the web app
(`https://app.morenagroup.co.za/api/v1`) and signs in with a device token (Sanctum), so it needs the backend
release from 9 Oct 2026 or later (`POST /auth/token`).

## What's in it

| Tab / screen | What it does |
|---|---|
| Sign in | Email + password, then the 6-digit 2FA code (or a recovery code) if the account has 2FA on. The token is kept in the phone's Keychain / Keystore and expires after 90 days. |
| Today | Appointments today/tomorrow, tasks due (tick to complete), hottest leads to follow up with one-tap WhatsApp. |
| Leads | Search, Open / New / Hot / All, lead score, call and WhatsApp from the list. Lead screen: status, POPIA consent, follow-up task, book a viewing. New lead uses the same duplicate warning as the web. |
| Deals | Pipeline value and *my commission*, filter by stage. Deal screen: advance stage, buyer/seller contacts, commission split, required documents, team notes with @mentions, activity. |
| Tasks | Open / done, tick to complete, long-press to delete, new task with due date and priority. |
| More | Calendar agenda, notifications, transfer-duty and bond calculators, links to the full web app and 2FA settings, sign out. |

HR and finance users see Today, Tasks and More (no leads/deals). Landlords and tenants are pointed to their web portal.

## Run it on your phone while developing

```
cd mobile
npm install
npx expo start
```
Scan the QR code with **Expo Go** (Android) or the Camera app (iPhone). To point at a test server instead of the
live site: `$env:MORENA_API_URL = "http://192.168.x.x:8000"; npx expo start`.

## Build an installable app (EAS Build, in Expo's cloud)

1. Create an access token at expo.dev → Account settings → Access tokens, then in PowerShell:
   `$env:EXPO_TOKEN = "paste-token-here"` (never save it in a file — this repo is public).
2. From the project root: `.\mobile\build.ps1` → Android test APK. When it finishes, the build page on
   expo.dev shows a QR code / download link; open it on an Android phone to install.
3. Play Store: `.\mobile\build.ps1 -Profile production` → `.aab` to upload in Google Play Console
   (one-off Google Play developer account, US$25).
4. iPhone: `.\mobile\build.ps1 -Platform ios` needs an Apple Developer account (US$99/year); EAS will ask
   for the Apple ID once and manage the certificates.

Bump `version` in `app.json` for each store release (build numbers are incremented automatically).

## Checks

```
npx tsc --noEmit     # type check
npx expo-doctor      # dependency / config check
```
