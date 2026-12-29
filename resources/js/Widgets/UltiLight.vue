<script setup lang="ts">
import { useDeviceState } from '@larahome/sdk'
import DiagnosticStatus, { type Diagnostic } from '../DiagnosticStatus.vue'
const state = useDeviceState<Diagnostic>()
</script>
<template>
  <DiagnosticStatus :state="state" />
</template>
