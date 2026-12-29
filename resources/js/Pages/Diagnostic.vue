<script setup lang="ts">
import { Link, usePoll } from '@inertiajs/vue3'
import { SettingsLayout, type Named } from '@larahome/sdk'
import DiagnosticStatus, { type Diagnostic } from '../DiagnosticStatus.vue'
defineProps<{
  widget: Named & { dashboard_id: number; sensor_id: number }
  preview: boolean
  diagnostic: Diagnostic
  ackMinutes?: number | null
  history: {
    data: { id: number; date: string; value: string; detail: string }[]
    prev_page_url?: string
    next_page_url?: string
  }
}>()
usePoll(60000, { only: ['diagnostic', 'history', 'ackMinutes'] })
function duration(seconds: number) {
  return Math.floor(seconds / 86400) + ' j ' + Math.floor(seconds % 86400 / 3600) + ' h '
    + Math.floor(seconds % 3600 / 60) + ' min ' + seconds % 60 + ' s'
}
</script>
<template>
  <SettingsLayout :widget="widget" :preview="preview">
    <section class="panel">
      <h2>Diagnostic UltiLight</h2>
      <DiagnosticStatus :state="diagnostic" />
      <p v-if="diagnostic.reportAt">Dernier rapport détaillé le {{ new Date(diagnostic.reportAt).toLocaleString('fr-FR') }}. Les compteurs et niveaux correspondent à ce rapport.</p>
      <p v-if="diagnostic.incidents == null">Rapport classique · Le compteur inclut les écritures répétées. Un statut OK ne confirme pas une transaction récente.</p>
      <template v-else>
        <p v-if="diagnostic.sharedFault">{{ diagnostic.detail }} · Vérifier en priorité les éléments communs aux deux modules.</p>
        <dl>
          <dt>Dernier acquittement au moment du rapport</dt>
          <dd>{{ diagnostic.ackAge == null ? 'Aucun' : (diagnostic.ackAge === 65534 ? 'Au moins ' : '') + duration(diagnostic.ackAge) }}</dd>
          <dt>Durée depuis le démarrage</dt><dd>{{ diagnostic.uptime == null ? '—' : duration(diagnostic.uptime) }}</dd>
          <dt>Cause du démarrage</dt><dd>{{ diagnostic.reset ?? '—' }}</dd>
          <dt>Consignes des canaux 1 à 4 (%)</dt><dd>{{ diagnostic.targets ?? '—' }}</dd>
          <dt>Dernières écritures acquittées (%)</dt><dd>{{ diagnostic.applied ?? '—' }}</dd>
          <template v-if="ackMinutes != null && diagnostic.timeout === 180">
            <dt>Minutes avec rapport positif sur 24 h</dt><dd>{{ ackMinutes }} / 1 440</dd>
          </template>
        </dl>
        <p>Un tiret indique une valeur inconnue. Un acquittement I²C ne confirme pas la luminosité physique. Avec UltiLight 2.3, un signal de présence sans compteur est envoyé toutes les cinq minutes en régime stable.</p>
      </template>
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
dl { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: .55rem 1rem; margin-block: 1rem; }
dd { font-weight: 700; overflow-wrap: anywhere; }
.reports { overflow: auto; }
h2 { font-weight: 800; margin-bottom: .75rem; }
section > p { margin-block: .75rem; }
</style>
