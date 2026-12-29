import { definePlugin } from '@larahome/sdk'

export default definePlugin({
  id: 'tchoblond59/laralight',
  widgets: {
    dimmer: () => import('./Widgets/LaraLight.vue'),
    ultilight: () => import('./Widgets/UltiLight.vue'),
  },
  pages: {
    Settings: () => import('./Pages/Settings.vue'),
    Diagnostic: () => import('./Pages/Diagnostic.vue'),
  },
  frameClass: item => item.component === 'dimmer' && (item.value ?? 0) > 0 ? 'sunny' : '',
})
