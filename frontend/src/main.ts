import '@fontsource-variable/inter'
import '@fontsource-variable/vazirmatn'
import './style.css'

import PrimeVue from 'primevue/config'
import Tooltip from 'primevue/tooltip'
import { createApp } from 'vue'
import App from './App.vue'
import { router } from './router'
import { BeaconPreset } from './theme/preset'

const app = createApp(App)

app.use(PrimeVue, {
  theme: {
    preset: BeaconPreset,
    options: {
      darkModeSelector: '.app-dark',
      cssLayer: { name: 'primevue', order: 'theme, base, primevue' },
    },
  },
})
app.directive('tooltip', Tooltip)
app.use(router)
app.mount('#app')
