// Brand tokens (same values as the web app's ui.css). On the platform app the brand colours are the chosen agency's
// (read when the app starts — see workspace.ts); the names stay "maroon" so screens don't change.
import { workspace } from './workspace';

const brand = workspace?.brand;

export const colors = {
  ink: '#1c1a19',
  maroon: brand?.primary ?? '#7a1528',
  maroonDark: brand?.dark ?? '#561020',
  maroonLight: brand?.light ?? '#c23552',
  rose: brand?.light ?? '#e2607e',
  paper: '#ffffff',
  cream: '#faf8f6',
  line: '#e8e3e0',
  lineSoft: '#f1ede9',
  ash: '#6b6660',
  success: '#2f7d5a',
  successBg: '#eaf3ee',
  warning: '#c07c1e',
  warningBg: '#fbf3e3',
  danger: '#b42318',
  dangerBg: '#f5e9e9',
  info: '#3b4cca',
  infoBg: '#eef0fb',
  whatsapp: '#1a7f45',
  whatsappBg: '#e9f7ef',
};

export const radius = { sm: 8, md: 12, lg: 16, pill: 999 };
export const space = (n: number) => n * 4;
