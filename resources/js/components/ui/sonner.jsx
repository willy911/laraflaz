import { Toaster as Sonner } from 'sonner';

/**
 * Wrapper Toaster sonner (pengganti `next-themes` milik wuzzuser).
 * Tema mengikuti preferensi sistem; bisa dipaksa lewat prop `theme`.
 *
 * Gaya solid mengikuti toast wuzzuser/flazpedia.com: sukses hijau, error
 * merah, warning kuning, info biru — teks & ikon putih di latar solid.
 * Variable sonner di-override inline agar warna solid berlaku juga saat
 * tema gelap, sementara toast netral tetap memakai token tema aplikasi.
 */
const SOLID_TOAST_STYLE = {
  '--normal-bg': 'var(--popover)',
  '--normal-text': 'var(--popover-foreground)',
  '--normal-border': 'var(--border)',
  '--border-radius': '0.5rem',
  '--success-bg': '#22c55e',
  '--success-border': '#22c55e',
  '--success-text': '#ffffff',
  '--error-bg': 'var(--destructive, #ef4444)',
  '--error-border': 'var(--destructive, #ef4444)',
  '--error-text': '#ffffff',
  '--warning-bg': '#eab308',
  '--warning-border': '#eab308',
  '--warning-text': '#ffffff',
  '--info-bg': '#3b82f6',
  '--info-border': '#3b82f6',
  '--info-text': '#ffffff',
};

const Toaster = ({
  theme = 'system',
  position = 'top-right',
  duration = 3000,
  richColors = true,
  closeButton = true,
  style,
  toastOptions,
  ...props
}) => {
  return (
    <Sonner
      theme={theme}
      position={position}
      duration={duration}
      richColors={richColors}
      closeButton={closeButton}
      className="toaster group"
      style={{ ...SOLID_TOAST_STYLE, ...style }}
      toastOptions={{ duration, closeButton, ...toastOptions }}
      {...props}
    />
  );
};

export { Toaster };
