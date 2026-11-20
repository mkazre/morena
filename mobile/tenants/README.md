# Premium branded apps (one per agency)

Each agency on the branded-app add-on gets its own app in the stores, locked to its workspace and in its colours.

1. Copy `example.json` to `<slug>.json` (the slug is the workspace address, e.g. `acme`) and fill in:
   - `name`: the app name under the icon (max ~12 characters shows best);
   - `brandColor`;
   - `iosBundleId` and `androidPackage`: unique, e.g. `za.co.acmehomes.crm`;
   - `easProjectId`: create a project with `eas project:create` under the agency's (or our) Expo account.
2. Put the images in `tenants/<slug>/`:
   - `icon.png` (1024×1024, no transparency);
   - `adaptive-icon.png` (Android foreground, 1024×1024);
   - `splash.png`.
3. Build and submit under the agency's own Apple / Google accounts (credentials are stored in EAS, never in git):
   - `APP_TENANT=<slug> eas build --profile branded --platform all`
   - `APP_TENANT=<slug> eas submit --profile branded`
   - Or run the **Branded app** GitHub Action (Actions → Branded app → Run workflow → slug). It needs the `EXPO_TOKEN` repository secret.
4. Later fixes reach every branded app without a store release: `APP_TENANT=<slug> eas update --branch production`.

The shared app (`APP_VARIANT=platform`) serves every other agency: people type their workspace address once.
