// Extends app.json. One code base, three kinds of build:
//
//   Morena's own app (default)          eas build --profile production
//     MORENA_API_URL lets a test build point at another server (e.g. http://localhost:8000).
//
//   The shared platform app             APP_VARIANT=platform eas build --profile platform
//     People type their workspace address once; the app then takes that agency's colours, logo and modules.
//
//   A premium branded app for one agency  APP_TENANT=acme eas build --profile branded
//     Name, icons, colours, store ids and its EAS project come from tenants/acme.json (see tenants/README.md);
//     the app is locked to that agency's workspace and published under the agency's own store accounts.
const fs = require('fs');
const path = require('path');

const PLATFORM_URL = process.env.PLATFORM_URL || 'https://morenacrm.co.za';

module.exports = ({ config }) => {
  // OTA updates: fixes reach phones the same day, without a store release (same native runtime only).
  const base = {
    ...config,
    runtimeVersion: { policy: 'appVersion' },
    updates: { url: `https://u.expo.dev/${config.extra.eas.projectId}`, fallbackToCacheTimeout: 0 },
    plugins: [...config.plugins, ['expo-notifications', { color: '#7a1528' }], 'expo-updates'],
    extra: { ...config.extra, apiUrl: process.env.MORENA_API_URL || config.extra.apiUrl },
  };

  const tenant = process.env.APP_TENANT;
  if (tenant) {
    const file = path.join(__dirname, 'tenants', tenant + '.json');
    if (!fs.existsSync(file)) throw new Error('No tenants/' + tenant + '.json — copy tenants/example.json');
    const t = JSON.parse(fs.readFileSync(file, 'utf8'));
    const asset = (p, fallback) => (p ? path.join('tenants', tenant, p) : fallback);
    return {
      ...base,
      name: t.name,
      slug: t.easSlug || 'crm-' + tenant,
      owner: t.easOwner || base.owner,
      scheme: t.scheme || 'crm' + tenant.replace(/[^a-z0-9]/g, ''),
      icon: asset(t.icon, base.icon),
      ios: { ...base.ios, bundleIdentifier: t.iosBundleId },
      android: { ...base.android, package: t.androidPackage, adaptiveIcon: { ...base.android.adaptiveIcon, foregroundImage: asset(t.adaptiveIcon, base.android.adaptiveIcon.foregroundImage), backgroundColor: t.brandColor || '#FFFFFF' } },
      plugins: base.plugins.map((p) => (Array.isArray(p) && p[0] === 'expo-splash-screen' ? ['expo-splash-screen', { ...p[1], image: asset(t.splash, p[1].image), backgroundColor: t.splashBackground || '#FFFFFF' }]
        : Array.isArray(p) && p[0] === 'expo-notifications' ? ['expo-notifications', { color: t.brandColor || '#7a1528' }] : p)),
      updates: { ...base.updates, url: `https://u.expo.dev/${t.easProjectId}` },
      extra: { ...base.extra, platformUrl: t.platformUrl || PLATFORM_URL, workspace: t.workspace, eas: { projectId: t.easProjectId } },
    };
  }

  if (process.env.APP_VARIANT === 'platform') {
    return {
      ...base,
      name: process.env.PLATFORM_APP_NAME || 'Morena CRM',
      slug: 'morena-crm-platform',
      ios: { ...base.ios, bundleIdentifier: 'za.co.morenacrm.app' },
      android: { ...base.android, package: 'za.co.morenacrm.app' },
      extra: { ...base.extra, platformUrl: PLATFORM_URL, eas: { projectId: process.env.PLATFORM_EAS_PROJECT_ID || base.extra.eas.projectId } },
    };
  }

  return base;
};
