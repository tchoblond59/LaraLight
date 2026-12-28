import { definePlugin } from '@larahome/sdk'

export default definePlugin({
  id: 'tchoblond59/laralight',
  widgets: { dimmer: () => import('./Widgets/LaraLight.vue') },
  pages: { Settings: () => import('./Pages/Settings.vue') },
  frameClass: item => (item.value ?? 0) > 0 ? 'sunny' : '',
})
