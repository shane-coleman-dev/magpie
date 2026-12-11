<script setup lang="ts">
import { ref, watch } from 'vue'
import Card from '@/shared/components/Card.vue'
import type { Preferences } from '../types'

/**
 * Free-form experience, notes and lessons beyond the resume. Draft
 * application answers draw on it alongside the resume; left empty, they
 * use the resume alone. Scoring doesn't read it.
 */
const props = defineProps<{
    preferences: Preferences
    errors: Record<string, string[]>
    saving: boolean
}>()

const emit = defineEmits<{ save: [context: string | null] }>()

const text = ref(props.preferences.application_context ?? '')
watch(
    () => props.preferences.application_context,
    (value) => (text.value = value ?? ''),
)
</script>

<template>
    <Card
        title="Context"
        subtitle="Experience, stories, notes and lessons that aren't on your resume: projects, wins, why you're looking, salary or start-date preferences. Draft application answers use this alongside your resume. Leave it empty to use the resume alone."
    >
        <q-input
            v-model="text"
            type="textarea"
            outlined
            counter
            maxlength="20000"
            input-style="min-height: 240px; font-size: 14px"
            :error="!!errors.application_context"
            :error-message="errors.application_context?.[0]"
        />
        <div class="flex flex-nowrap! items-center gap-3">
            <q-btn
                unelevated
                no-caps
                color="accent"
                label="Save context"
                :loading="saving"
                :disable="text === (preferences.application_context ?? '')"
                @click="emit('save', text.trim() === '' ? null : text)"
            />
            <slot name="status" />
        </div>
    </Card>
</template>
