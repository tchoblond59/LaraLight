<script setup lang="ts">
import { Link, usePoll } from '@inertiajs/vue3'
import { SettingsLayout, type Named } from '@larahome/sdk'
import DiagnosticStatus, { type Diagnostic } from '../DiagnosticStatus.vue'
defineProps<{
  widget: Named & { dashboard_id: number; sensor_id: number }
  preview: boolean
  diagnostic: Diagnostic
  history: {
    data: { id: number; date: string; value: string; detail: string }[]
    prev_page_url?: string
    next_page_url?: string
  }
}>()
usePoll(60000, { only: ['diagnostic', 'history'] })
</script>
<template>
  <SettingsLayout :widget="widget" :preview="preview">
    <section class="panel">
      <h2>Diagnostic UltiLight</h2>
      <DiagnosticStatus :state="diagnostic" />
      <p>Un rapport est attendu chaque minute. Le compteur inclut les écritures répétées et repart à zéro à l’initialisation.</p>
    </section>
    <section class="panel">
      <h2>Rapports d’erreur I²C</h2>
      <p>Plusieurs rapports peuvent concerner le même incident.</p>
      <div v-if="history.data.length" class="reports">
        <table>
          <thead><tr><th>Réception</th><th>Diagnostic</th><th>Trame</th></tr></thead>
          <tbody><tr v-for="row in history.data" :key="row.id">
            <td>{{ new Date(row.date).toLocaleString('fr-FR') }}</td><td>{{ row.detail }}</td><td><code>{{ row.value }}</code></td>
          </tr></tbody>
        </table>
      </div>
      <p v-else>Aucun rapport d’erreur sur cette page.</p>
      <nav class="actions" aria-label="Historique I²C">
        <Link v-if="history.prev_page_url" :href="history.prev_page_url">Précédent</Link>
        <Link v-if="history.next_page_url" :href="history.next_page_url">Suivant</Link>
      </nav>
    </section>
  </SettingsLayout>
</template>
<style scoped>
.reports { overflow: auto; }
h2 { font-weight: 800; margin-bottom: .75rem; }
section > p { margin-block: .75rem; }
</style>
