<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { HvacMode, StopInput } from '@/api/types'
import { timeToMinutes } from '@/lib/datetime'

defineProps<{ mode: HvacMode; busy?: boolean }>()
const emit = defineEmits<{ confirm: [stop: StopInput]; close: [] }>()

const { t } = useI18n()

const choices = [
  { id: '60', minutes: 60, label: '1 h' },
  { id: '120', minutes: 120, label: '2 h' },
  { id: '240', minutes: 240, label: '4 h' },
  { id: 'time', minutes: null, label: '' },
]

const choice = ref('120')
const time = ref('22:00')

function confirm(): void {
  const minutes = choices.find((c) => c.id === choice.value)?.minutes
  if (minutes) {
    emit('confirm', { durationMinutes: minutes })
    return
  }
  const untilMinuteOfDay = timeToMinutes(time.value)
  if (untilMinuteOfDay !== null) emit('confirm', { untilMinuteOfDay })
}
</script>

<template>
  <div class="stop-panel">
    <p class="stop-title">
      {{ mode === 'cool' ? t('stop.titleCool') : t('stop.titleHeat') }}
    </p>
    <div class="stop-choices" role="group" :aria-label="t('stop.group')">
      <button
        v-for="c in choices"
        :key="c.id"
        type="button"
        class="pill"
        :class="{ on: choice === c.id }"
        :aria-pressed="choice === c.id"
        :data-test="`stop-choice-${c.id}`"
        @click="choice = c.id"
      >
        {{ c.minutes ? c.label : t('stop.untilTime') }}
      </button>
    </div>
    <input
      v-if="choice === 'time'"
      v-model="time"
      class="input stop-time"
      type="time"
      :aria-label="t('stop.time')"
      data-test="stop-time"
    />
    <div class="actions">
      <button type="button" class="btn text" @click="emit('close')">
        {{ t('common.cancel') }}
      </button>
      <button
        type="button"
        class="btn filled"
        :disabled="busy || (choice === 'time' && !time)"
        data-test="stop-confirm"
        @click="confirm"
      >
        {{ t('stop.start') }}
      </button>
    </div>
  </div>
</template>

<style scoped>
.stop-panel {
  border-top: 1px solid var(--divider);
  padding-top: 12px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.stop-title {
  margin: 0;
  font-size: 14px;
  font-weight: 500;
}
.stop-choices {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
.stop-time {
  max-width: 160px;
}
</style>
