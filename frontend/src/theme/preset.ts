import { definePreset } from '@primeuix/themes'
import Aura from '@primeuix/themes/aura'

/**
 * Beacon design tokens for PrimeVue (styled mode).
 *
 * Direction: a night-harbor control room. Neutrals lean toward deep sea green
 * instead of generic blue-grey, the interactive colour is a calm teal, and the
 * warm "beacon" amber is kept for the live signal only (see style.css).
 */
export const BeaconPreset = definePreset(Aura, {
  semantic: {
    primary: {
      50: '#effaf8',
      100: '#d3f3ee',
      200: '#a9e6de',
      300: '#74d3c8',
      400: '#3fb9ae',
      500: '#1f9d94',
      600: '#0f7f7a',
      700: '#0d6662',
      800: '#0e5250',
      900: '#0e4443',
      950: '#052a2a',
    },
    focusRing: {
      width: '2px',
      style: 'solid',
      offset: '2px',
    },
    formField: {
      borderRadius: '{border.radius.md}',
      paddingX: '0.75rem',
      paddingY: '0.55rem',
    },
    colorScheme: {
      light: {
        surface: {
          0: '#ffffff',
          50: '#f3f6f6',
          100: '#e9eeee',
          200: '#d8e0e0',
          300: '#bcc9c9',
          400: '#8fa1a2',
          500: '#667a7c',
          600: '#4b5e60',
          700: '#364648',
          800: '#223033',
          900: '#14221f',
          950: '#0b1516',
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
          color: '{primary.800}',
          focusColor: '{primary.900}',
        },
      },
      dark: {
        surface: {
          0: '#ffffff',
          50: '#e6eeee',
          100: '#c6d3d3',
          200: '#9fb2b3',
          300: '#7a9092',
          400: '#566c6f',
          500: '#3a4e51',
          600: '#2a3c40',
          700: '#1d2d31',
          800: '#112025',
          900: '#0d181c',
          950: '#081013',
        },
        primary: {
          color: '{primary.400}',
          contrastColor: '{surface.950}',
          hoverColor: '{primary.300}',
          activeColor: '{primary.200}',
        },
        highlight: {
          background: 'color-mix(in srgb, {primary.400}, transparent 86%)',
          focusBackground: 'color-mix(in srgb, {primary.400}, transparent 78%)',
          color: '{primary.200}',
          focusColor: '{primary.100}',
        },
      },
    },
  },
  components: {
    button: {
      root: { borderRadius: '{border.radius.md}' },
    },
    card: {
      root: { borderRadius: '{border.radius.lg}' },
    },
    dialog: {
      root: { borderRadius: '{border.radius.lg}' },
    },
    datatable: {
      headerCell: {
        color: '{text.muted.color}',
        padding: '0.65rem 1rem',
      },
      bodyCell: { padding: '0.7rem 1rem' },
      colorScheme: {
        light: { headerCell: { background: '{surface.50}' } },
        dark: { headerCell: { background: '{surface.800}' } },
      },
    },
  },
})
