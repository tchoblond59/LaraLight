<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Activity, CircleAlert, RadioTower } from '@lucide/vue'

export type Diagnostic = {
  address: string | null
  errors: number | null
  code: number | null
  detail: string | null
  seen: string | null
  lastError: string | null
  timeout: number
  reportAt?: string | null
  incidents?: number
  recoveries?: number
  sharedFault?: boolean
  ackAge?: number | null
  uptime?: number
  reset?: string
  targets?: string
  applied?: string
}
const props = defineProps<{ state: Diagnostic }>()
const now = ref(Date.now())
let timer: ReturnType<typeof setInterval>
onMounted(() => { timer = setInterval(() => { now.value = Date.now() }, 1000) })
onUnmounted(() => clearInterval(timer))
const stale = computed(() => props.state.seen && now.value - Date.parse(props.state.seen) >= props.state.timeout * 1000)
const label = computed(() => {
  if (!props.state.address) return 'Adresse enfant invalide'
  if (!props.state.seen) return 'Aucun rapport reçu'
  if (stale.value) return `Silence depuis ${props.state.timeout / 60} min ou plus`
  if (props.state.sharedFault) return 'Défaut simultané des deux variateurs'
  return props.state.detail ?? 'Rapport illisible'
})
function stamp(date: string) {
  return new Date(date).toLocaleString('fr-FR', { dateStyle: 'short', timeStyle: 'medium' })
}
</script>
<template>
  <div class="diagnostic">
    <strong role="status" :class="{ alert: stale || state.code != null, unknown: !state.detail }">
      <component :is="stale ? RadioTower : state.code != null || !state.detail ? CircleAlert : Activity" :size="17" aria-hidden="true" />
      {{ label }}
    </strong>
    <p v-if="state.address">I²C {{ state.address }} · {{ state.errors ?? '—' }} erreur{{ state.errors === 1 ? '' : 's' }}</p>
    <p v-if="state.incidents != null">Incidents {{ state.incidents }} · Bus rétabli {{ state.recoveries ?? '—' }} fois</p>
    <p v-if="state.seen">Reçu le {{ stamp(state.seen) }}</p>
    <p v-if="state.lastError">Dernier ERR le {{ stamp(state.lastError) }}</p>
  </div>
</template>
<style scoped>
.diagnostic { margin-block: auto; font-size: .79rem; line-height: 1.45; }
strong { display: flex; align-items: center; gap: .35rem; font-size: .91rem; color: #116443; margin-bottom: .25rem; }
svg { flex-shrink: 0; }
strong.unknown { color: #785019; }
strong.alert { color: #a42520; }
</style>
