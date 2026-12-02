import { definePreset } from '@primeuix/themes'
import Aura from '@primeuix/themes/aura'

/**
 * Beacon design tokens for PrimeVue (styled mode).
 * Brand: signal blue as primary, deep blue-slate neutrals, amber reserved for
 * the "beacon light" accent / warnings (see style.css).
 */
export const BeaconPreset = definePreset(Aura, {
  semantic: {
    primary: {
      50: '#eff8ff',
      100: '#dbeefe',
      200: '#bfe1fe',
      300: '#93cffd',
      400: '#60b3fa',
      500: '#3b94f6',
      600: '#2574eb',
      700: '#1d5ed8',
      800: '#1e4daf',
      900: '#1e438a',
      950: '#172a54',
    },
    colorScheme: {
      light: {
        surface: {
          0: '#ffffff',
          50: '#f6f8fb',
          100: '#eef1f6',
          200: '#dde3ec',
          300: '#c3ccda',
          400: '#8f9bb0',
          500: '#667388',
          600: '#4b576b',
          700: '#364156',
          800: '#232c3d',
          900: '#161d2c',
          950: '#0b101b',
        },
        primary: {
          color: '{primary.600}',
          contrastColor: '#ffffff',
          hoverColor: '{primary.700}',
          activeColor: '{primary.800}',
        },
        highlight: {
          background: '{primary.50}',
          focusBackground: '{primary.100}',
          color: '{primary.700}',
          focusColor: '{primary.800}',
        },
      },
      dark: {
        surface: {
          0: '#ffffff',
          50: '#e8ecf4',
          100: '#c9d1e0',
          200: '#a3aec4',
          300: '#7b88a0',
          400: '#566379',
          500: '#3b475c',
          600: '#2a3447',
          700: '#1e2636',
          800: '#151b29',
          900: '#0f1420',
          950: '#0a0e17',
        },
        primary: {
          color: '{primary.400}',
          contrastColor: '{surface.950}',
          hoverColor: '{primary.300}',
          activeColor: '{primary.200}',
        },
        highlight: {
          background: 'color-mix(in srgb, {primary.400}, transparent 84%)',
          focusBackground: 'color-mix(in srgb, {primary.400}, transparent 76%)',
          color: 'rgba(255,255,255,.87)',
          focusColor: 'rgba(255,255,255,.87)',
        },
      },
    },
  },
  components: {
    button: {
      root: { borderRadius: '{border.radius.lg}' },
    },
    card: {
      root: { borderRadius: '{border.radius.xl}' },
    },
    datatable: {
      headerCell: { color: '{text.muted.color}' },
      colorScheme: {
        light: { headerCell: { background: '{surface.50}' } },
        dark: { headerCell: { background: '{surface.800}' } },
      },
    },
  },
})
