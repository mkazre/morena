// Push notifications: ask once, then tell the server this phone's Expo push token (POST /me/push-token).
// The server sends every in-app notification (bell) to the phone too.
import Constants from 'expo-constants';
import * as Device from 'expo-device';
import * as Notifications from 'expo-notifications';
import { router } from 'expo-router';
import { Platform } from 'react-native';
import { api } from './api';
import { colors } from './theme';

Notifications.setNotificationHandler({
  handleNotification: async () => ({ shouldShowBanner: true, shouldShowList: true, shouldPlaySound: true, shouldSetBadge: true }),
});

let registered = false;

export async function registerPush(): Promise<void> {
  if (registered || Platform.OS === 'web' || !Device.isDevice) return;
  registered = true;
  if (Platform.OS === 'android') {
    await Notifications.setNotificationChannelAsync('default', { name: 'Notifications', importance: Notifications.AndroidImportance.HIGH, lightColor: colors.maroon });
  }
  let { status } = await Notifications.getPermissionsAsync();
  if (status !== 'granted') status = (await Notifications.requestPermissionsAsync()).status;
  if (status !== 'granted') return;
  const projectId = (Constants.expoConfig?.extra as any)?.eas?.projectId ?? Constants.easConfig?.projectId;
  const token = (await Notifications.getExpoPushTokenAsync(projectId ? { projectId } : undefined)).data;
  await api('/me/push-token', { method: 'POST', body: { token, platform: Platform.OS, device: [Device.manufacturer, Device.modelName].filter(Boolean).join(' ') } });

  // Tapping a notification opens what it is about (the server sends { url: '/deal/12' } etc.).
  Notifications.addNotificationResponseReceivedListener((r) => {
    const url = (r.notification.request.content.data as any)?.url;
    if (typeof url === 'string' && url.startsWith('/')) router.push(url as any);
  });
}
