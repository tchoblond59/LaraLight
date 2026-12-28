<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useDevice, useDeviceAction, useDeviceState } from '@larahome/sdk'
const item = useDevice()
const { busy, can, execute } = useDeviceAction()
const level = ref(item.value.value ?? 0)
watch(() => [item.value.value, busy.value], () => { level.value = item.value.value ?? 0 })
const state = useDeviceState<{ mode?: string }>()
const lit = computed(() => (item.value.value ?? 0) > 0)
function toggle() {
  execute('level', { value: lit.value ? 0 : 100 })
}
</script>
<template>
    <div class="my-auto flex items-center justify-between gap-2 py-3">
      <div class="flex items-center gap-3">
        <svg viewBox="0 0 56 60" width="50" height="55" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" aria-hidden="true">
          <circle v-if="lit" cx="28" cy="27" r="26" fill="#ffdf81" stroke="none"/>
          <path d="M21 43C21 35 13 34 13 24a15 15 0 0 1 30 0c0 10-8 11-8 19Z" :fill="lit ? '#fffae5' : '#f3f5ef'"/>
          <path d="M22 48h12m-10 5h8M28 42V31l-5-5m5 5 5-5"/>
        </svg>
        <strong class="text-xl tabular-nums">{{ item.value == null ? '—' : !lit ? 'Éteint' : level + ' %' }}</strong>
      </div>
      <button class="switch" role="switch" :aria-checked="lit" :aria-label="item.name" :disabled="!can('level')" @click="toggle"><span/></button>
    </div>
    <input v-model.number="level" type="range" min="0" max="100" step="1" :aria-valuetext="level + ' %'" :disabled="!can('level')" class="w-full cursor-pointer accent-teal-900" :aria-label="'Luminosité ' + item.name" @change="execute('level', { value: level })">
    <label class="mt-3 flex items-center justify-between text-sm font-medium">Mode
      <select :value="state.mode || ''" :disabled="!can('mode')" class="rounded-lg bg-black/5 p-2" @change="execute('mode', { mode: ($event.target as HTMLSelectElement).value })">
        <option value="" disabled>Inconnu</option><option value="manual">Manuel</option><option value="auto">Auto</option><option value="time">Horaire</option>
      </select>
    </label>
</template>
