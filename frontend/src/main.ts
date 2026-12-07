import '@fontsource-variable/inter'
import '@fontsource-variable/vazirmatn'
import '@fontsource-variable/jetbrains-mono'
import './style.css'

import PrimeVue from 'primevue/config'
import ConfirmationService from 'primevue/confirmationservice'
import ToastService from 'primevue/toastservice'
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
app.use(ToastService)
app.use(ConfirmationService)
app.directive('tooltip', Tooltip)
app.use(router)
app.mount('#app')
