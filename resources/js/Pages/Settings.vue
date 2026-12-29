<script setup lang="ts">
import { Form, router } from '@inertiajs/vue3'
import { SettingsLayout, type Named } from '@larahome/sdk'
defineProps<{
  widget: Named & { dashboard_id: number; sensor_id: number }
  preview: boolean
  config?: Record<string, string | number> | null
  history?: Record<string, number | string>[]
  detectors?: number[]
  sensors?: Named[]; periods?: { id: number; from: string; to: string; light_level: number }[]; assigned?: number[]
}>()
const ranges = { delay: 'Délai après absence (min)', lux_limit: 'Seuil (lux)', level_min: 'Minimum (%)', level_max: 'Maximum (%)', dimmer_delay: 'Transition' }
const labels: Record<string, string> = { day: 'Jour', hour: 'Heure', temp_avg: 'Moyenne (°C)', value: 'Valeur', created_at: 'Date', total: 'Détections', month: 'Mois', kwh: 'kWh', prix: 'Coût' }
</script>
<template>
  <SettingsLayout :widget="widget" :preview="preview">
      <Form class="panel" method="post" :action="config ? '/LaraLight/widget/configuration/' + widget.id : '/LaraLight/config/create'">
        <h2>Éclairage</h2>
        <input type="hidden" name="relay_id" :value="widget.sensor_id">
        <div class="fields">
          <label>Mode<select name="mode" :value="config?.mode ?? 'manual'"><option value="manual">Manuel</option><option value="auto">Automatique</option><option value="time">Horaire</option></select></label>
          <label v-for="(label, name) in ranges" :key="name" v-show="config || name === 'delay' || name === 'lux_limit'">{{ label }}
            <input type="number" min="0" :name="name" :value="config?.[name] ?? (name === 'level_max' ? 100 : 0)" required>
          </label>
          <label>Luminosité
            <select name="lux_sensor" :value="config?.light_sensor_id ?? ''">
              <option value="">Sans capteur</option>
              <option v-for="s in sensors" :key="s.id" :value="s.id">{{ s.name }}</option>
            </select>
          </label>
        </div>
        <fieldset>
          <legend>Détecteurs de mouvement et de présence</legend>
          <p>La lumière reste allumée tant qu’un détecteur signale une présence. Chaque mouvement relance le délai.</p>
          <label v-for="s in sensors" :key="s.id" class="flex items-center gap-2">
            <input type="checkbox" name="detectors[]" :value="s.id" :checked="detectors?.includes(s.id)">
            {{ s.name }}
          </label>
        </fieldset>
        <div><input id="delay" type="checkbox" name="enable_delay" :checked="!!config?.enable_delay"> <label for="delay" style="display:inline">Activer le délai</label></div>
        <button :disabled="preview && !!config">Enregistrer</button>
      </Form>
      <Form class="panel" action="/LaraLight/config/createPeriod" method="post">
        <h2>Plages horaires</h2>
        <div class="fields"><label>De<input type="time" name="from" required></label><label>À<input type="time" name="to" required></label><label>Niveau (%)<input type="number" min="0" max="100" name="light_level" required></label></div>
        <button>Créer une plage</button>
      </Form>
      <div v-for="p in periods" :key="p.id" class="entry">
        <span>{{ p.from }} – {{ p.to }} · {{ p.light_level }} %</span>
        <button v-if="config" :disabled="assigned?.includes(p.id)" @click="router.post('/LaraLight/config/assignPeriod', {relay_id: widget.sensor_id, period: p.id})">{{ assigned?.includes(p.id) ? 'Associée' : 'Associer' }}</button>
      </div>
      <Form class="panel" method="post" action="/LaraLight/config/createCommand">
        <input type="hidden" name="sensor" :value="widget.sensor_id">
        <label>Nom de la commande<input name="name" required></label>
        <label>Action<select name="type"><option value="SET_LEVEL">Régler le niveau</option><option value="SWITCH_OFF_ALL">Tout éteindre</option><option value="SWITCH_ON_ALL">Tout allumer</option></select></label>
        <label>Niveau (%)<input type="number" name="value" min="0" max="100" value="100" required></label><button>Créer la commande</button>
      </Form>
    <section v-if="history" class="panel overflow-auto">
      <h2>Historique</h2><p v-if="!history.length">Aucune mesure.</p>
      <table v-else><thead><tr><th v-for="key in Object.keys(history[0])" :key="key">{{ labels[key] ?? key }}</th></tr></thead>
        <tbody><tr v-for="(row,i) in history" :key="i"><td v-for="(value,key) in row" :key="key">{{ key === 'created_at' ? new Date(value).toLocaleString('fr-FR') : value }}</td></tr></tbody>
      </table>
    </section>
  </SettingsLayout>
</template>
