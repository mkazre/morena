// Confirm / notice dialogs that work on phones (native Alert) and in the web preview (window.confirm/alert),
// because react-native-web's Alert does nothing.
import { Alert, Platform } from 'react-native';

export function confirm(title: string, message: string, okText = 'OK', destructive = false): Promise<boolean> {
  if (Platform.OS === 'web') return Promise.resolve(globalThis.confirm?.(title + (message ? '\n\n' + message : '')) ?? false);
  return new Promise((resolve) => Alert.alert(title, message, [
    { text: 'Cancel', style: 'cancel', onPress: () => resolve(false) },
    { text: okText, style: destructive ? 'destructive' : 'default', onPress: () => resolve(true) },
  ], { cancelable: true, onDismiss: () => resolve(false) }));
}

export function notice(title: string, message?: string) {
  if (Platform.OS === 'web') { globalThis.alert?.(title + (message ? '\n\n' + message : '')); return; }
  Alert.alert(title, message);
}
