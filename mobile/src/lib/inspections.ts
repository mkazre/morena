// Property condition reports: shapes from the API and the chunked photo/video upload.
import { File, Paths } from 'expo-file-system';
import type { ImagePickerAsset } from 'expo-image-picker';
import { Platform } from 'react-native';
import { apiForm } from './api';

export type Item = { key: string; label: string; condition: string | null; rating: number | null; notes: string | null; cost: number | null };
export type Room = { key: string; type: string; name: string; items: Item[] };
export type Media = { id: number; room_key: string | null; item_key: string | null; kind: 'photo' | 'video'; mime_type: string; size_bytes: number; caption: string | null; url: string; at: string };
export type Template = {
  conditions: { value: string; label: string }[];
  room_types: { type: string; label: string; repeatable: boolean; items: { key: string; label: string; rating: boolean }[] }[];
  meters: Record<string, string>;
  acknowledgements: { ack_house_rules: string; ack_pet_vaccinations: string };
  upload: { chunk_bytes: number; max_photo_mb: number; max_video_mb: number; photo_types: string[]; video_types: string[] };
};
export type InspectionSummary = {
  id: number; reference: string; type: 'incoming' | 'outgoing'; status: 'draft' | 'completed'; property_address: string | null; tenant_name: string | null;
  agent: string | null; inspection_date: string | null; progress: { done: number; total: number; percent: number }; media_count: number; completed_at: string | null;
};
export type Inspection = InspectionSummary & {
  inspection_time: string | null; tenant2_name: string | null; telephone: string | null; cellphone: string | null; email: string | null;
  landlord_agent_name: string | null; lease_start: string | null; lease_end: string | null; rooms: Room[]; meters: Record<string, string>;
  keys_count: number | null; remotes_count: number | null; keys_notes: string | null; comments: string | null;
  has_pets: boolean; ack_house_rules: boolean; ack_pet_vaccinations: boolean;
  signatures: Partial<Record<'agent' | 'tenant1' | 'tenant2', { name: string; at: string; url: string }>>;
  media: Media[]; missing: string[]; can_edit: boolean; can_reopen: boolean; declaration: string;
  comparison: null | { incoming_reference: string; items: Record<string, { condition: string | null; rating: number | null; notes: string | null; worse: boolean }>;
    worse: { room: string; item: string; was: string | null; now: string | null; notes: string | null; cost: number | null }[]; estimated_total: number };
};

const guessMime = (a: ImagePickerAsset) => a.mimeType || (a.type === 'video' ? 'video/mp4' : 'image/jpeg');

/**
 * Upload one picked photo/video. Small files go in one request; big videos are read 4 MB at a time
 * (the hosting caps a request at ~12 MB) and reassembled on the server. onProgress(0..1).
 */
export async function uploadAsset(inspectionId: number, asset: ImagePickerAsset, meta: { room_key?: string; item_key?: string; caption?: string },
  chunkBytes: number, onProgress?: (p: number) => void): Promise<Media> {
  const mime = guessMime(asset);
  const name = asset.fileName || (asset.type === 'video' ? 'video.mp4' : 'photo.jpg');
  const uploadId = Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
  const src = Platform.OS === 'web' ? null : new File(asset.uri);
  const size = asset.fileSize ?? src?.size ?? 0;
  const total = Math.max(1, Math.ceil(size / chunkBytes));
  const base = (index: number) => {
    const f = new FormData();
    f.append('upload_id', uploadId);
    f.append('index', String(index));
    f.append('total', String(total));
    f.append('filename', name);
    f.append('mime', mime);
    for (const [k, v] of Object.entries(meta)) if (v) f.append(k, v);
    return f;
  };

  if (total === 1 || !src) {
    const f = base(0);
    if (Platform.OS === 'web') {
      const blob = await (await fetch(asset.uri)).blob();
      f.append('chunk', blob as any, name);
    } else {
      f.append('chunk', { uri: asset.uri, name, type: mime } as any);
    }
    const res = await apiForm<{ status: string; media: Media }>('/inspections/' + inspectionId + '/media', f);
    onProgress?.(1);
    return res.media;
  }

  const handle = src.open();
  try {
    for (let i = 0; i < total; i++) {
      const bytes = handle.readBytes(Math.min(chunkBytes, size - i * chunkBytes));
      const part = new File(Paths.cache, `upload-${uploadId}-${i}.part`);
      part.create({ overwrite: true });
      part.write(bytes);
      const f = base(i);
      f.append('chunk', { uri: part.uri, name: 'part' + i, type: 'application/octet-stream' } as any);
      try {
        const res = await apiForm<{ status: string; media?: Media }>('/inspections/' + inspectionId + '/media', f);
        onProgress?.((i + 1) / total);
        if (res.status === 'done' && res.media) return res.media;
      } finally {
        part.delete();
      }
    }
  } finally {
    handle.close();
  }
  throw new Error('Upload did not finish');
}

export const CONDITION_TONE: Record<string, 'success' | 'warning' | 'danger' | 'neutral'> = { good: 'success', fair: 'warning', poor: 'danger', damaged: 'danger', na: 'neutral' };
