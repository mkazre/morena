// Header bell with the unread notification count; refreshes whenever the screen regains focus.
import { router, useFocusEffect } from 'expo-router';
import { useCallback, useState } from 'react';
import { Pressable, Text, View } from 'react-native';
import { api } from '../lib/api';
import { colors } from '../lib/theme';
import { Icon } from './ui';

export default function BellButton() {
  const [unread, setUnread] = useState(0);
  useFocusEffect(useCallback(() => { api<{ unread: number }>('/notifications/unread-count').then((r) => setUnread(r.unread)).catch(() => {}); }, []));
  return (
    <Pressable onPress={() => router.push('/notifications')} hitSlop={12} style={{ marginRight: 16 }} accessibilityLabel="Notifications">
      <Icon name="notifications-outline" size={23} />
      {unread > 0 ? (
        <View style={{ position: 'absolute', top: -5, right: -8, backgroundColor: colors.maroon, borderRadius: 9, minWidth: 18, height: 18, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 4 }}>
          <Text style={{ color: '#fff', fontSize: 10.5, fontWeight: '800' }}>{unread > 9 ? '9+' : unread}</Text>
        </View>
      ) : null}
    </Pressable>
  );
}

