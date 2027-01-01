<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { BoostInput, HvacMode } from '@/api/types'
import { useFormatter } from '@/composables/useFormatter'
import { mdiMinus, mdiPlus } from '@/lib/icons'
import HaIcon from './HaIcon.vue'

const props = defineProps<{
  mode: HvacMode
  /** The target in force, null while the room is off. */
  target: number | null
  /** The most demanding preset of the room, null when they are all off. */
  comfort: number | null
  busy?: boolean
}>()
const emit = defineEmits<{ confirm: [boost: BoostInput]; close: [] }>()

const { t } = useI18n()
const fmt = useFormatter()

const MIN = 5
const MAX = 35
const STEP = 0.5
const FIRST_STEP = 1.5

const durations = [
  { id: '30', minutes: 30, label: '30 min' },
  { id: '60', minutes: 60, label: '1 h' },
  { id: '120', minutes: 120, label: '2 h' },
  { id: 'next', minutes: null, label: '' },
]

const temperature = ref(initial())
const duration = ref('60')

/** A bit more than the target in force, and at least the comfort of the room (it may be off or set back). */
function initial(): number {
  const cool = props.mode === 'cool'
  const comfort = props.comfort ?? (cool ? 25 : 20)
  if (props.target === null) return comfort
  return clamp(
    cool
      ? Math.min(comfort, props.target - FIRST_STEP)
      : Math.max(comfort, props.target + FIRST_STEP),
  )
}

function clamp(value: number): number {
  return Math.min(MAX, Math.max(MIN, Math.round(value * 10) / 10))
}

const difference = computed(() => {
  if (props.target === null) return ''
  const gap = Math.round((temperature.value - props.target) * 10) / 10
  if (gap === 0) return ''
  return t('boost.difference', {
    delta: fmt.value.delta(Math.abs(gap), gap < 0 ? '−' : '+'),
    target: fmt.value.temperature(props.target),
  })
})

function confirm(): void {
  const chosen = durations.find((d) => d.id === duration.value)
  emit(
    'confirm',
    chosen?.minutes
      ? { target: temperature.value, durationMinutes: chosen.minutes }
      : { target: temperature.value, untilNextSlot: true },
  )
}
</script>

<template>
  <div class="boost-panel">
    <p class="boost-title">
      {{ mode === 'cool' ? t('boost.titleCool') : t('boost.titleHeat') }}
    </p>
    <div class="boost-stepper">
      <button
        type="button"
        class="icon-btn outlined"
        :aria-label="t('boost.decrease')"
        :disabled="temperature <= MIN"
        data-test="boost-dec"
        @click="temperature = clamp(temperature - STEP)"
      >
        <HaIcon :path="mdiMinus" :size="18" />
      </button>
      <span class="boost-target" aria-live="polite" data-test="boost-target">{{
        fmt.temperature(temperature)
      }}</span>
      <button
        type="button"
        class="icon-btn outlined"
        :aria-label="t('boost.increase')"
        :disabled="temperature >= MAX"
        data-test="boost-inc"
        @click="temperature = clamp(temperature + STEP)"
      >
        <HaIcon :path="mdiPlus" :size="18" />
      </button>
    </div>
    <p v-if="difference" class="muted boost-label" data-test="boost-difference">{{ difference }}</p>
    <p class="muted boost-label">{{ t('boost.duration') }}</p>
    <div class="boost-durations" role="group" :aria-label="t('boost.durationGroup')">
      <button
        v-for="d in durations"
        :key="d.id"
        type="button"
        class="pill"
        :class="{ on: duration === d.id }"
        :aria-pressed="duration === d.id"
        :data-test="`boost-duration-${d.id}`"
        @click="duration = d.id"
      >
        {{ d.minutes ? d.label : t('boost.nextSlot') }}
      </button>
    </div>
    <div class="actions">
      <button type="button" class="btn text" @click="emit('close')">
        {{ t('common.cancel') }}
      </button>
      <button
        type="button"
        class="btn filled"
        :disabled="busy"
        data-test="boost-confirm"
        @click="confirm"
      >
        {{ t('boost.start') }}
      </button>
    </div>
  </div>
</template>

<style scoped>
.boost-panel {
  border-top: 1px solid var(--divider);
  padding-top: 12px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.boost-title {
  margin: 0;
  font-size: 14px;
  font-weight: 500;
}
.boost-stepper {
  display: flex;
  align-items: center;
  gap: 12px;
}
.boost-target {
  font-size: 24px;
  font-weight: 500;
  min-width: 96px;
  text-align: center;
}
.boost-label {
  margin: 0;
  font-size: 13px;
}
.boost-durations {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}
</style>
