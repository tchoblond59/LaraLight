<script setup lang="ts">
import { Form, router, useForm, usePoll } from '@inertiajs/vue3'
import { SettingsLayout, type Named } from '@larahome/sdk'
import { computed, ref, watch } from 'vue'
import { Hand, Radar, Clock3, Sun, SlidersHorizontal, Zap, Check, RefreshCw, Download } from '@lucide/vue'

type Parameter = 'level_min' | 'level_max' | 'dimmer_delay' | 'enable_delay'
type SyncState = {
  status: 'waiting' | 'waiting_mismatch' | 'pending' | 'synced' | 'mismatch' | 'timeout'
  desired: number
  reported: number | null
  acknowledged: number
  attempts: number
  retry_at: string | null
}

const props = defineProps<{
  widget: Named & { dashboard_id: number; sensor_id: number }
  preview: boolean
  sync?: Partial<Record<Parameter, SyncState>>
  config?: Record<string, string | number> | null
  history?: Record<string, number | string>[]
  detectors?: number[]
  sensors?: Named[]; periods?: { id: number; from: string; to: string; light_level: number }[]; assigned?: number[]
}>()
const modes = [
  { id: 'manual', icon: Hand, title: 'Manuel', help: 'Vous allumez et éteignez la lumière vous-même.' },
  { id: 'auto', icon: Radar, title: 'Automatique', help: 'Une détection allume la lumière si la pièce est assez sombre.' },
  { id: 'time', icon: Clock3, title: 'Horaire', help: 'Une détection allume la lumière uniquement pendant les plages associées, quelle que soit la luminosité.' },
]
const dimmer = [
  { name: 'level_min', title: 'Intensité minimale', help: 'Niveau le plus bas du variateur quand la lampe est allumée.', unit: '%' },
  { name: 'level_max', title: 'Intensité maximale', help: 'Niveau le plus élevé autorisé par le variateur.', unit: '%' },
  { name: 'dimmer_delay', title: 'Durée de transition', help: 'Durée du fondu de 0 à 100 %, de 0 à 255 secondes.', unit: 's' },
] as const
const transition = ref(props.config?.dimmer_delay ?? 3)
const fade = ref(props.config ? !!Number(props.config.enable_delay) : true)
const luxSensor = ref(props.config?.light_sensor_id ?? '')
const threshold = ref(props.config?.lux_limit ?? 0)
const delay = ref(props.config?.delay ?? 0)
const minimum = ref<number | string>(props.config?.level_min ?? 0)
const maximum = ref<number | string>(props.config?.level_max ?? 100)
const invalidRange = computed(() => Number(minimum.value) > Number(maximum.value))
const { start, stop } = usePoll(4000, { only: ['sync'] }, { autoStart: false })
watch(() => !!props.config && !props.preview, enabled => enabled ? start() : stop(), { immediate: true })

function formatValue(field: Parameter, value: number | null) {
  if (value == null) return '—'
  if (field === 'enable_delay') return Number(value) ? 'Activé' : 'Désactivé'
  return value + (field === 'dimmer_delay' ? ' s' : ' %')
}

const readings = computed(() => [...dimmer, { name: 'enable_delay' as const, title: 'Fondu progressif' }].map(field => {
  const state = props.sync?.[field.name]
  const status = state?.status === 'waiting_mismatch' ? 'mismatch'
    : state?.status === 'waiting' ? 'pending' : state?.status
  const received = Number(state?.acknowledged) && (status === 'pending' || status === 'timeout')
  const labels = { synced: 'Synchronisé', pending: 'En attente', mismatch: 'Valeur différente', timeout: 'Sans confirmation' }
  return {
    ...field, state,
    status: received ? 'received' : status,
    label: received ? 'Réception confirmée' : status ? labels[status] : 'Non vérifié',
    desired: formatValue(field.name, state?.desired ?? Number(props.config?.[field.name] ?? 0)),
    reported: formatValue(field.name, state?.reported ?? null),
  }
}))
const mode = ref(props.config?.mode ?? 'manual')
const automatic = computed(() => mode.value === 'auto')
const usesDetection = computed(() => mode.value !== 'manual')
const syncRequest = useForm({})
const importRequest = useForm({})
function importSettings() {
  stop()
  importRequest.post('/LaraLight/widget/' + props.widget.id + '/import', {
    preserveScroll: true,
    preserveState: true,
    only: ['config', 'sync', 'errors'],
    onSuccess: page => {
      const updated = page.props.config as Record<Parameter, number>
      minimum.value = updated.level_min
      maximum.value = updated.level_max
      transition.value = updated.dimmer_delay
      fade.value = !!Number(updated.enable_delay)
    },
    onFinish: start,
  })
}

function forceSync() {
  syncRequest.post('/LaraLight/widget/' + props.widget.id + '/sync', {
    preserveScroll: true,
    preserveState: true,
    only: ['sync', 'errors'],
  })
}

const savingPeriod = ref(false)

function setPeriod(period: number, assigned: boolean) {
  savingPeriod.value = true
  router.post('/LaraLight/config/assignPeriod', {
    widget_id: props.widget.id, relay_id: props.widget.sensor_id, period, assigned,
  }, {
    preserveScroll: true,
    preserveState: true,
    onFinish: () => { savingPeriod.value = false },
  })
}

const action = ref('SET_LEVEL')
const search = ref('')
const selected = ref([...(props.detectors ?? [])])
const matches = computed(() => props.sensors?.filter(s => s.name.toLowerCase().includes(search.value.trim().toLowerCase())) ?? [])
const labels: Record<string, string> = { day: 'Jour', hour: 'Heure', temp_avg: 'Moyenne (°C)', value: 'Valeur', created_at: 'Date', total: 'Détections', month: 'Mois', kwh: 'kWh', prix: 'Coût' }
</script>
<template>
  <SettingsLayout :widget="widget" :preview="preview">
    <Form class="panel lighting" method="post" :action="config ? '/LaraLight/widget/configuration/' + widget.id : '/LaraLight/config/create'" v-slot="{ processing, recentlySuccessful, errors }">
      <input type="hidden" name="relay_id" :value="widget.sensor_id">
      <h2 id="mode-title">Mode d’éclairage</h2>
      <div class="grid-row" role="radiogroup" aria-labelledby="mode-title">
        <label v-for="item in modes" :key="item.id" class="mode" :class="{ active: mode === item.id }">
          <span class="line"><component :is="item.icon" :size="20" />{{ item.title }}
            <input v-model="mode" type="radio" name="mode" :value="item.id">
          </span>
          <small>{{ item.help }}</small>
        </label>
      </div>

      <input v-if="!automatic" type="hidden" name="lux_limit" :value="config?.lux_limit ?? 0">
      <input v-if="!usesDetection" type="hidden" name="delay" :value="config?.delay ?? 0">
      <section v-show="usesDetection">
        <h3><Sun :size="19" /> {{ automatic ? 'Allumage et extinction' : 'Extinction' }}</h3>
        <div class="grid-row">
          <label v-show="automatic">Capteur de luminosité
            <small>En mode automatique, sans capteur, la lumière s’allume à chaque détection.</small>
            <select name="lux_sensor" v-model="luxSensor">
              <option value="">Sans capteur</option>
              <option v-for="s in sensors" :key="s.id" :value="s.id">{{ s.name }}</option>
            </select>
          </label>
          <label v-show="automatic">Seuil de luminosité
            <small>En mode automatique, au-dessus de cette valeur, la lumière reste éteinte.</small>
            <span class="unit"> <input type="number" min="0" name="lux_limit" :disabled="!automatic" v-model="threshold" required>lux</span>
          </label>
          <label>Délai avant extinction
            <small>En modes automatique et horaire, chaque mouvement relance ce délai. Une présence maintient l’éclairage.</small>
            <span class="unit"><input type="number" min="0" name="delay" :disabled="!usesDetection" v-model="delay" required>min</span>
          </label>
        </div>
      </section>

      <section v-if="config">
        <h3><SlidersHorizontal :size="19" /> Variateur</h3>
        <div class="grid-row">
          <label v-for="field in dimmer" :key="field.name">{{ field.title }}
            <small>{{ field.help }}</small>
            <span class="unit">
              <input v-if="field.name === 'level_min'" v-model="minimum" type="number" min="0" max="100" name="level_min" required :aria-invalid="invalidRange" :aria-describedby="invalidRange ? 'range-error' : undefined">
              <input v-else-if="field.name === 'level_max'" v-model="maximum" type="number" min="0" max="100" name="level_max" required :aria-invalid="invalidRange" :aria-describedby="invalidRange ? 'range-error' : undefined">
              <input v-else type="number" min="0" max="255" name="dimmer_delay" v-model="transition" required>
              {{ field.unit }}
            </span>
          </label>
        </div>
        <p v-if="invalidRange" id="range-error" role="alert">Le minimum ne peut pas dépasser le maximum.</p>
        <label class="line timer"><input type="checkbox" name="enable_delay" v-model="fade">
          <span>Activer le fondu progressif
            <small>La lumière change progressivement d’intensité. Décochez pour un changement immédiat.</small>
          </span>
        </label>
        <div class="feedback">
          <div class="line sync-heading">
            <h4>Synchronisation du variateur</h4>
            <button type="button" class="line" aria-describedby="sync-help"
              :disabled="preview || processing || importRequest.processing || syncRequest.processing" @click="forceSync">
              <RefreshCw :size="16" aria-hidden="true" />
              {{ syncRequest.processing ? 'Envoi en cours…' : 'Forcer la synchronisation' }}
            </button>
            <button type="button" class="line" aria-describedby="import-help"
              :disabled="preview || processing || importRequest.processing || syncRequest.processing" @click="importSettings">
              <Download :size="16" aria-hidden="true" />
              {{ importRequest.processing ? 'Lecture en cours…' : 'Récupérer depuis le module' }}
            </button>
          </div>
          <small v-if="preview" id="sync-help">Aperçu local · La communication avec le variateur est désactivée.</small>
          <small v-else id="sync-help">Forcer la synchronisation envoie les quatre réglages enregistrés au module. Les modifications en cours restent dans le formulaire.</small>
          <small id="import-help">La récupération remplace les quatre réglages du variateur dans LaraHome, y compris les saisies en cours. Nécessite UltiLight 2.2 ou ultérieur.</small>
          <small v-if="importRequest.recentlySuccessful" role="status">Réglages du module appliqués dans LaraHome.</small>
          <small v-for="error in importRequest.errors" :key="error" role="alert">{{ error }}</small>
          <small v-if="syncRequest.recentlySuccessful" role="status">Synchronisation relancée.</small>
          <small v-for="error in syncRequest.errors" :key="error" role="alert">{{ error }}</small>
          <ul aria-live="polite">
            <li v-for="row in readings" :key="row.name" class="reading">
              <strong>{{ row.title }}</strong>
              <span>Consigne <strong>{{ row.desired }}</strong></span>
              <span>Module <strong>{{ row.reported }}</strong></span>
              <span class="result" :data-state="row.status">
                {{ row.label }}
                <small v-if="row.state?.attempts">
                  {{ Number(row.state.acknowledged) ? 'ACK reçu' : 'ACK non reçu' }} · {{ row.state.attempts }}/3
                </small>
              </span>
            </li>
          </ul>
          <small v-if="readings.some(row => row.state?.retry_at)">Envoi en cours · Après un ACK, une valeur ou 2 s sans réponse, passage au réglage suivant. Trois envois maximum par réglage.</small>
          <small>L’ACK confirme la réception. Seule la valeur renvoyée confirme le réglage. Sans réponse, le résultat reste inconnu.</small>
        </div>
      </section>

      <fieldset v-show="usesDetection">
        <legend><span class="line"><Radar :size="19" /> Mouvement et présence <b>{{ selected.length }}</b></span></legend>
        <small id="detector-help">Cochez les capteurs qui détectent un mouvement ou une présence dans cette pièce.</small>
        <input v-if="(sensors?.length ?? 0) > 6" v-model="search" type="search" aria-label="Rechercher un détecteur" aria-describedby="detector-help" placeholder="Rechercher un détecteur…">
        <div class="devices">
          <label v-for="s in sensors" v-show="matches.includes(s)" :key="s.id" class="line" :class="{ active: selected.includes(s.id) }">
            <input v-model="selected" type="checkbox" name="detectors[]" :value="s.id">{{ s.name }}
          </label>
          <small v-if="!matches.length">{{ search ? 'Aucun résultat pour cette recherche.' : 'Aucun capteur disponible.' }}</small>
        </div>
      </fieldset>
      <p v-for="(error, key) in errors" :key="key" role="alert">{{ error }}</p>
      <div class="line save">
        <small v-if="recentlySuccessful" role="status">Réglages enregistrés</small>
        <button :disabled="invalidRange || processing || importRequest.processing || syncRequest.processing || (preview && !!config)">Enregistrer l’éclairage</button>
      </div>
    </Form>

    <section v-show="usesDetection" class="panel lighting">
      <h2><Clock3 :size="21" /> Plages horaires</h2>
      <small>Chaque plage fixe l’intensité à la détection. {{ automatic ? 'Hors plage, l’intensité est de 100 %.' : 'Hors plage, une détection ne déclenche aucun allumage.' }}</small>
      <div v-for="p in periods" :key="p.id" class="line period">
        <strong>{{ p.from.slice(0, 5) }} – {{ p.to.slice(0, 5) }}</strong>
        <b>{{ p.light_level }} %</b>
        <span v-if="assigned?.includes(p.id)" class="line"><Check :size="16" /> Associée</span>
        <button v-if="config" type="button" :disabled="savingPeriod" :class="{ secondary: assigned?.includes(p.id) }"
          @click="setPeriod(p.id, !assigned?.includes(p.id))">
          {{ assigned?.includes(p.id) ? 'Dissocier' : 'Associer' }}
        </button>
      </div>
      <small v-if="!config">Enregistrez l’éclairage avant d’associer une plage.</small>
      <details :open="!periods?.length">
        <summary>Créer une plage</summary>
        <Form action="/LaraLight/config/createPeriod" method="post">
          <div class="grid-row">
            <label>Début<input type="time" name="from" required></label>
            <label>Fin<input type="time" name="to" required></label>
            <label>Intensité (%)<input type="number" min="0" max="100" name="light_level" required></label>
          </div>
          <button>Créer la plage</button>
        </Form>
      </details>
    </section>

    <section class="panel lighting">
      <h2><Zap :size="21" /> Commandes</h2>
      <details>
        <summary>Créer une commande</summary>
        <Form method="post" action="/LaraLight/config/createCommand" v-slot="{ recentlySuccessful }">
          <input type="hidden" name="sensor" :value="widget.sensor_id">
          <div class="grid-row">
            <label>Nom de la commande<input name="name" placeholder="Ex. Lecture" required></label>
            <label>Action<select v-model="action" name="type"><option value="SET_LEVEL">Régler le niveau</option><option value="SWITCH_OFF_ALL">Tout éteindre</option><option value="SWITCH_ON_ALL">Tout allumer</option></select></label>
            <label v-if="action === 'SET_LEVEL'">Intensité (%)<input type="number" name="value" min="0" max="100" value="100" required></label>
          </div>
          <button>Créer la commande</button>
          <small v-if="recentlySuccessful" role="status">Commande créée</small>
        </Form>
      </details>
    </section>
    <section v-if="history" class="panel overflow-auto">
      <h2>Historique</h2><p v-if="!history.length">Aucune mesure.</p>
      <table v-else><thead><tr><th v-for="key in Object.keys(history[0])" :key="key">{{ labels[key] ?? key }}</th></tr></thead>
        <tbody><tr v-for="(row,i) in history" :key="i"><td v-for="(value,key) in row" :key="key">{{ key === 'created_at' ? new Date(value).toLocaleString('fr-FR') : value }}</td></tr></tbody>
      </table>
    </section>
  </SettingsLayout>
</template>

<style scoped>
.lighting {
  --accent: #115e55;
  --edge: #dce7e3;
  grid-template-columns: minmax(0, 1fr);
  accent-color: var(--accent);
  container-type: inline-size;
}
.lighting :is(h2, h3), .lighting .line { display: flex; align-items: center; gap: .6rem; }
.lighting :is(h3, legend) { font-weight: 800; margin-bottom: .85rem; }
.lighting :is(svg, summary) { color: var(--accent); }
.lighting small { font-size: .85rem; font-weight: 500; line-height: 1.5; }
.lighting section, .lighting fieldset, .lighting details { border-top: 1px solid var(--edge); padding-top: 1rem; min-width: 0; }
.lighting legend { float: left; width: 100%; }
.lighting legend + small { clear: both; }
.grid-row, .devices { display: grid; gap: 1rem; }
.grid-row label { grid-template-rows: auto 1fr auto; min-width: 0; }
@container (min-width: 44rem) {
  .grid-row { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
.lighting .mode, .devices label { padding: .9rem; border: 1px solid var(--edge); border-radius: .85rem; cursor: pointer; }
.lighting .mode { gap: .6rem; font-size: 1rem; }
.lighting .active { background: #edf9f4; border-color: var(--accent); box-shadow: inset 0 0 0 1px var(--accent); }
.mode input, .period > :last-child { margin-left: auto; }
.lighting input:is([type=checkbox], [type=radio]) { flex: none; width: 1.1rem; height: 1.1rem; }
.lighting :focus-visible { outline: 3px solid #19796d; outline-offset: 3px; }
.lighting .unit { white-space: nowrap; display: flex; align-items: center; border: 1px solid #b9c9c4; border-radius: .65rem; padding-right: .9rem; color: #526962; gap: .4rem; }
.lighting .unit input[type=number] { border: none; color: #143e37; font-weight: 800; }
.lighting .timer, .period { background: #f5f8f7; border-radius: .8rem; padding: .85rem; }
.timer, .devices, .lighting input[type=search], .lighting form { margin-top: 1rem; }
.devices { grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); max-height: 15rem; overflow: auto; gap: .5rem; padding: .25rem; }
.lighting b { background: #dff3ea; color: var(--accent); padding: .2rem .65rem; border-radius: 2rem; font-size: .85rem; }
.period button.secondary { color: var(--accent); background: white; border: 1px solid var(--edge); }
.period button.secondary:hover { border-color: var(--accent); }
.save { justify-content: flex-end; }
.period, .save { flex-wrap: wrap; font-size: .9rem; color: var(--accent); }
summary { cursor: pointer; font-weight: 750; }
.lighting form { display: grid; gap: 1rem; }
.feedback { margin-top: 1.4rem; }
.sync-heading { flex-wrap: wrap; justify-content: space-between; margin-bottom: .6rem; }
.feedback h4 { font-weight: 800; margin-bottom: .3rem; }
.feedback ul { margin-block: .8rem; }
.reading { display: grid; align-items: center; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .45rem; padding: .8rem 0; border-top: 1px solid var(--edge); font-size: .85rem; }
.reading > strong, .result { grid-column: 1 / -1; }
.result { font-weight: 800; color: #526962; }
.result[data-state=synced] { color: #11635b; }
.result[data-state=received] { color: #155e9b; }
.result:is([data-state=pending], [data-state=timeout]) { color: #895008; }
.result[data-state=mismatch] { color: #962626; }
@container (min-width: 44rem) {
  .reading { grid-template-columns: 1.4fr 1fr 1fr 1.2fr; }
  .reading > strong, .result { grid-column: auto; }
  .result { text-align: right; }
}
</style>
