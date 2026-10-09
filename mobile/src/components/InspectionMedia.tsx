// Photo/video thumbnails for an inspection (tap a photo to view it full screen, a video opens in the phone's player)
// and the capture buttons: take a photo, record a video, or pick from the gallery.
import { useState } from 'react';
import { Image, Linking, Modal, Pressable, ScrollView, Text, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import type { Media } from '../lib/inspections';
import { colors } from '../lib/theme';
import { Icon } from './ui';

export function MediaStrip({ media, onDelete, size = 76 }: { media: Media[]; onDelete?: (m: Media) => void; size?: number }) {
  const [open, setOpen] = useState<Media | null>(null);
  const insets = useSafeAreaInsets();
  if (!media.length) return null;
  return (
    <>
      <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={{ gap: 8 }}>
        {media.map((m) => (
          <Pressable key={m.id} onPress={() => (m.kind === 'video' ? Linking.openURL(m.url) : setOpen(m))}
            style={{ width: size, height: size, borderRadius: 10, overflow: 'hidden', backgroundColor: colors.lineSoft, borderWidth: 1, borderColor: colors.line }}>
            {m.kind === 'photo'
              ? <Image source={{ uri: m.url }} style={{ width: '100%', height: '100%' }} resizeMode="cover" />
              : <View style={{ flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.ink }}><Icon name="play-circle" size={30} color="#fff" /><Text style={{ color: '#fff', fontSize: 10, marginTop: 2 }}>Video</Text></View>}
            {onDelete ? (
              <Pressable onPress={() => onDelete(m)} hitSlop={6} accessibilityLabel="Delete"
                style={{ position: 'absolute', top: 3, right: 3, width: 22, height: 22, borderRadius: 11, backgroundColor: 'rgba(0,0,0,0.6)', alignItems: 'center', justifyContent: 'center' }}>
                <Icon name="close" size={14} color="#fff" />
              </Pressable>
            ) : null}
          </Pressable>
        ))}
      </ScrollView>
      <Modal visible={!!open} transparent animationType="fade" onRequestClose={() => setOpen(null)}>
        <View style={{ flex: 1, backgroundColor: 'rgba(0,0,0,0.94)', justifyContent: 'center' }}>
          {open ? <Image source={{ uri: open.url }} style={{ width: '100%', height: '80%' }} resizeMode="contain" /> : null}
          {open?.caption ? <Text style={{ color: '#fff', textAlign: 'center', padding: 12 }}>{open.caption}</Text> : null}
          <Pressable onPress={() => setOpen(null)} hitSlop={10} accessibilityLabel="Close"
            style={{ position: 'absolute', top: insets.top + 12, right: 16, width: 40, height: 40, borderRadius: 20, backgroundColor: 'rgba(255,255,255,0.15)', alignItems: 'center', justifyContent: 'center' }}>
            <Icon name="close" size={24} color="#fff" />
          </Pressable>
        </View>
      </Modal>
    </>
  );
}

export function CaptureButtons({ onCapture, busy }: { onCapture: (source: 'photo' | 'video' | 'gallery') => void; busy?: boolean }) {
  const btn = (source: 'photo' | 'video' | 'gallery', icon: any, label: string) => (
    <Pressable key={source} disabled={busy} onPress={() => onCapture(source)}
      style={({ pressed }) => ({ flexDirection: 'row', alignItems: 'center', gap: 5, paddingHorizontal: 10, paddingVertical: 7, borderRadius: 8, borderWidth: 1, borderColor: colors.line, backgroundColor: '#fff', opacity: busy ? 0.5 : pressed ? 0.8 : 1 })}>
      <Icon name={icon} size={16} />
      <Text style={{ fontSize: 12.5, fontWeight: '600', color: colors.ink }}>{label}</Text>
    </Pressable>
  );
  return (
    <View style={{ flexDirection: 'row', flexWrap: 'wrap', gap: 8 }}>
      {btn('photo', 'camera-outline', 'Photo')}
      {btn('video', 'videocam-outline', 'Video')}
      {btn('gallery', 'images-outline', 'Gallery')}
    </View>
  );
}
