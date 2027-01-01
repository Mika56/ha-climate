<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, unwrap } from '@/api/client'
import type { BoostInput, RoomStatus, Season, StopInput } from '@/api/types'
import { useErrorReporter } from '@/composables/useErrorReporter'
import { useFormatter } from '@/composables/useFormatter'
import { useReason } from '@/composables/useReason'
import { mdiFire, mdiFlash, mdiPencil, mdiPower, mdiSnowflake } from '@/lib/icons'
import { roomActivity } from '@/lib/rooms'
import { useLiveStore } from '@/stores/live'
import { usePresetStore } from '@/stores/presets'
import BoostPanel from './BoostPanel.vue'
import HaIcon from './HaIcon.vue'
import StopPanel from './StopPanel.vue'

const props = defineProps<{ status: RoomStatus; season: Season; now: Date }>()

const { t, te } = useI18n()
const fmt = useFormatter()
const { reasonText } = useReason()
const presets = usePresetStore()
const live = useLiveStore()
const report = useErrorReporter()

const panel = ref<'boost' | 'stop' | null>(null)
const busy = ref(false)

interface Badge {
  tone: string
  label: string
}

const mode = computed(() => (props.season === 'winter' ? 'heat' : 'cool'))
const activityState = computed(() => roomActivity(props.status))
const running = computed(() => activityState.value !== 'idle')
const icon = computed(() => (mode.value === 'heat' ? mdiFire : mdiSnowflake))
const iconTone = computed(() => {
  if (!running.value) return 'tone-neutral'
  return mode.value === 'heat' ? 'tone-heat' : 'tone-cool'
})
const activity = computed(() => {
  if (!running.value) return t('overview.activity.idle')
  if (activityState.value === 'on') return t('overview.activity.on')
  return mode.value === 'heat' ? t('overview.activity.heating') : t('overview.activity.cooling')
})

/** What the devices are actually set to in Home Assistant, whatever HA Climate decided. */
const applied = computed(() => {
  const parts = props.status.devices.map((d) => {
    const key = `hvac.${d.state ?? 'unknown'}`
    const label = te(key) ? t(key) : (d.state ?? t('hvac.unknown'))
    return d.targetTemperature !== null && d.state !== 'off'
      ? `${label} ${fmt.value.temperature(d.targetTemperature)}`
      : label
  })
  return [...new Set(parts)].join(' · ')
})

const reasonParams = computed(() => props.status.decision.reason.params)
const presetLabel = computed(() => {
  const override = props.status.override
  if (override?.type === 'manual') return t('overview.manual')
  const key = reasonParams.value.preset
  return typeof key === 'string' ? presets.label(key) : ''
})

const targetTone = computed(() => {
  if (props.status.decision.target === null) return 'muted'
  return mode.value === 'cool' ? 'tone-cool' : 'tone-heat'
})

const pausedHint = computed(() => (props.status.paused ? t('pause.boostDisabled') : undefined))

const reasonCode = computed(() => props.status.decision.reason.code.replace(/^reason\./, ''))

/** What switches a room off without preventing a boost: it is how the house is warmed up before a return. */
const ABSENCES = ['house_empty', 'vacation', 'room_vacant']
const canBoost = computed(
  () =>
    !props.status.override &&
    (props.status.decision.mode !== 'off' || ABSENCES.includes(reasonCode.value)),
)
const canStop = computed(
  () => props.status.override?.type !== 'stop' && reasonCode.value !== 'no_device',
)

/** The boost, stop or manual setting in force, shown apart so it cannot be missed. */
const override = computed(() => {
  const current = props.status.override
  if (!current) return null
  const wording = {
    boost: {
      title: t('overview.boostTitle', {
        delta: fmt.value.delta(current.delta ?? 0, mode.value === 'cool' ? '−' : '+'),
      }),
      reason: 'boost',
      cancel: t('overview.cancelBoost'),
    },
    manual: {
      title: t('overview.manualTitle', {
        target: current.target === null ? t('hvac.off') : fmt.value.temperature(current.target),
      }),
      reason: 'manual_override',
      cancel: t('overview.cancelManual'),
    },
    stop: {
      title: t('overview.stopTitle'),
      reason: 'stopped',
      cancel: t('overview.cancelStop'),
    },
  }[current.type]
  return {
    title: wording.title,
    end: current.endsAt
      ? t('overview.overrideEnds', {
          time: fmt.value.smart(current.endsAt, props.now),
          remaining: fmt.value.remaining(current.endsAt, props.now),
        })
      : t('overview.overrideEndsNextSlot'),
    effective: reasonCode.value === wording.reason,
    cancel: wording.cancel,
  }
})

/** The device whose command the anti-cycling protection holds back the longest, if any. */
const deferred = computed(() => {
  let latest: { until: string; starting: boolean } | null = null
  for (const { deferredUntil: until, state } of props.status.devices) {
    if (until && (!latest || Date.parse(until) > Date.parse(latest.until))) {
      latest = { until, starting: state === 'off' }
    }
  }
  return latest
})

/** What the reason alone does not say: why a room somebody is in, or due to start, is still off. */
const notes = computed<string[]>(() => {
  const out: string[] = []
  const { decision, facts } = props.status
  if (facts.presence === 'occupied' && decision.mode === 'off' && reasonCode.value === 'schedule') {
    out.push(t('overview.presentButOff'))
  }
  if (facts.presence === 'confirming' && facts.occupiedAt) {
    out.push(t('overview.confirming', { time: fmt.value.smart(facts.occupiedAt, props.now) }))
  }
  if (deferred.value) {
    const { until, starting } = deferred.value
    out.push(
      t(starting ? 'overview.startDeferred' : 'overview.stopDeferred', {
        time: fmt.value.smart(until, props.now),
      }),
    )
  }
  return out
})

const badges = computed<Badge[]>(() => {
  const out: Badge[] = []
  const { facts, alerts } = props.status
  if (props.status.paused) out.push({ tone: 'tone-info', label: t('pause.simulation') })
  const code = reasonCode.value
  if (facts.openingOpenSince && code === 'opening_open') {
    out.push({
      tone: 'tone-warn',
      label: t('badge.windowOpen', {
        duration: fmt.value.since(facts.openingOpenSince, props.now),
      }),
    })
  }
  if (alerts.some((a) => a.type === 'entity_unavailable')) {
    out.push({ tone: 'tone-error', label: t('badge.sensorUnavailable') })
  }
  if (alerts.some((a) => a.type === 'device_unresponsive')) {
    out.push({ tone: 'tone-error', label: t('badge.deviceUnresponsive') })
  }
  if (facts.presence === 'occupied') out.push({ tone: 'tone-ok', label: t('badge.occupied') })
  if (facts.presence === 'confirming') {
    out.push({ tone: 'tone-info', label: t('badge.confirming') })
  } else if (facts.roomVacantSince) {
    out.push({
      tone: 'tone-neutral',
      label: t('badge.vacant', { duration: fmt.value.since(facts.roomVacantSince, props.now) }),
    })
  }
  if (code === 'house_empty') out.push({ tone: 'tone-neutral', label: t('badge.houseEmpty') })
  if (code === 'vacation') out.push({ tone: 'tone-info', label: t('badge.vacation') })
  if (code === 'preheat') out.push({ tone: 'tone-info', label: t('badge.preheat') })
  if (deferred.value) out.push({ tone: 'tone-neutral', label: t('badge.antiCycling') })
  return out
})

async function startBoost(boost: BoostInput): Promise<void> {
  busy.value = true
  try {
    live.upsert(
      await unwrap(
        api.POST('/api/rooms/{roomId}/boost', {
          params: { path: { roomId: props.status.roomId } },
          body: boost,
        }),
      ),
    )
    panel.value = null
  } catch (error) {
    report(error)
  } finally {
    busy.value = false
  }
}

async function startStop(stop: StopInput): Promise<void> {
  busy.value = true
  try {
    live.upsert(
      await unwrap(
        api.POST('/api/rooms/{roomId}/stop', {
          params: { path: { roomId: props.status.roomId } },
          body: stop,
        }),
      ),
    )
    panel.value = null
  } catch (error) {
    report(error)
  } finally {
    busy.value = false
  }
}

async function cancelOverride(): Promise<void> {
  busy.value = true
  try {
    live.upsert(
      await unwrap(
        api.DELETE('/api/rooms/{roomId}/override', {
          params: { path: { roomId: props.status.roomId } },
        }),
      ),
    )
  } catch (error) {
    report(error)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <article class="card room-card" :aria-label="status.name">
    <div class="room-head">
      <span class="room-icon" :class="iconTone" aria-hidden="true"><HaIcon :path="icon" /></span>
      <div class="room-title">
        <h3>{{ status.name }}</h3>
        <p class="muted" data-test="activity">{{ activity }}</p>
      </div>
      <RouterLink
        class="icon-btn"
        :to="`/rooms/${status.roomId}`"
        :aria-label="t('overview.configure', { name: status.name })"
      >
        <HaIcon :path="mdiPencil" />
      </RouterLink>
    </div>

    <div class="room-temps">
      <div class="stack">
        <span class="muted small">{{ t('overview.current') }}</span>
        <span class="current" data-test="current">{{
          fmt.temperature(status.currentTemperature)
        }}</span>
      </div>
      <div class="stack">
        <span class="muted small">
          {{ status.paused ? t('overview.wouldApply') : t('overview.target')
          }}<template v-if="presetLabel"> · {{ presetLabel }}</template>
        </span>
        <span class="target" :class="targetTone" data-test="target">
          {{
            status.decision.target === null
              ? t('overview.off')
              : fmt.temperature(status.decision.target)
          }}
        </span>
      </div>
    </div>

    <p v-if="status.devices.length" class="muted small applied" data-test="applied">
      {{ t('overview.applied') }} <span class="applied-value">{{ applied }}</span>
    </p>

    <div
      v-if="override"
      class="override"
      :class="status.override?.type === 'boost' ? 'tone-warn' : 'tone-info'"
      data-test="override"
    >
      <div class="override-text">
        <strong>{{ override.title }}</strong>
        <span class="small">{{ override.end }}</span>
        <span v-if="!override.effective" class="small" data-test="override-no-effect">
          {{ t('overview.overrideNoEffect') }}
        </span>
      </div>
      <button
        type="button"
        class="btn override-cancel"
        data-test="cancel-override"
        :disabled="status.paused || busy"
        :title="pausedHint"
        @click="cancelOverride"
      >
        {{ override.cancel }}
      </button>
    </div>

    <div class="badges">
      <span v-for="badge in badges" :key="badge.label" class="chip" :class="badge.tone">
        {{ badge.label }}
      </span>
    </div>
    <div class="reason small" data-test="explanation">
      <p data-test="reason">{{ reasonText(status.decision.reason, status.decision.mode) }}</p>
      <p v-for="note in notes" :key="note" class="muted" data-test="note">{{ note }}</p>
    </div>

    <div class="actions">
      <button
        v-if="canBoost && !panel"
        type="button"
        class="btn"
        data-test="boost-open"
        :disabled="status.paused"
        :title="pausedHint"
        @click="panel = 'boost'"
      >
        <HaIcon :path="mdiFlash" :size="18" />{{ t('overview.boost') }}
      </button>
      <button
        v-if="canStop && !panel"
        type="button"
        class="btn"
        data-test="stop-open"
        :disabled="status.paused"
        :title="pausedHint"
        @click="panel = 'stop'"
      >
        <HaIcon :path="mdiPower" :size="18" />{{ t('overview.stop') }}
      </button>
    </div>
    <BoostPanel
      v-if="panel === 'boost' && !status.paused"
      :mode="mode"
      :busy="busy"
      @confirm="startBoost"
      @close="panel = null"
    />
    <StopPanel
      v-if="panel === 'stop' && !status.paused"
      :mode="mode"
      :busy="busy"
      @confirm="startStop"
      @close="panel = null"
    />
  </article>
</template>

<style scoped>
.room-card {
  padding: 16px;
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.room-head {
  display: flex;
  align-items: center;
  gap: 12px;
}
.room-icon {
  display: inline-flex;
  width: 40px;
  height: 40px;
  border-radius: 50%;
  align-items: center;
  justify-content: center;
  flex: none;
}
.room-title {
  flex: 1;
  min-width: 0;
}
.room-title h3 {
  margin: 0;
  font-size: 16px;
  font-weight: 500;
}
.room-title p,
.reason p {
  margin: 0;
}
.small {
  font-size: 13px;
}
.room-temps {
  display: flex;
  gap: 24px;
  align-items: flex-end;
}
.room-temps .small {
  font-size: 12px;
}
.current {
  font-size: 30px;
  line-height: 36px;
}
.target {
  font-size: 20px;
  font-weight: 500;
  line-height: 28px;
  background: transparent;
}
.applied {
  margin: 0;
}
.applied-value {
  color: var(--text);
}
.badges {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  min-height: 26px;
}
.reason {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.override {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px 12px;
  padding: 10px 12px;
  border-radius: 12px;
}
.override-text {
  flex: 1;
  min-width: 140px;
  display: flex;
  flex-direction: column;
  gap: 2px;
}
.override-cancel {
  border-color: currentColor;
  color: inherit;
}
</style>
