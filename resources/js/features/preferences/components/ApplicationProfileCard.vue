<script setup lang="ts">
import { reactive, watch } from 'vue'
import Card from '@/shared/components/Card.vue'
import type { ApplicationProfile, Preferences } from '../types'

/**
 * The only details application prep types into a job's form (to reach
 * the steps with questions). Blank fields fall back to what was read
 * from the resume, shown as the placeholder.
 */
const props = defineProps<{
    preferences: Preferences
    errors: Record<string, string[]>
    saving: boolean
}>()

const emit = defineEmits<{ save: [profile: ApplicationProfile] }>()

const fields: Array<{ key: keyof ApplicationProfile; label: string }> = [
    { key: 'first_name', label: 'First name' },
    { key: 'last_name', label: 'Last name' },
    { key: 'email', label: 'Email' },
    { key: 'phone', label: 'Phone' },
    { key: 'linkedin', label: 'LinkedIn URL' },
    { key: 'website', label: 'Website' },
    { key: 'location', label: 'Location (city, state)' },
]

const form = reactive<Record<string, string>>({})

function reset() {
    for (const { key } of fields) form[key] = props.preferences.application_profile?.[key] ?? ''
}
reset()
watch(() => props.preferences.application_profile, reset)

function save() {
    const profile: ApplicationProfile = {}
    for (const { key } of fields) profile[key] = form[key].trim() === '' ? null : form[key].trim()
    emit('save', profile)
}
</script>

<template>
    <Card
        title="Application details"
        subtitle="For the application-questions job: the only fields it types into a form, with your resume, to reach the questions. It never submits. Blank fields use what's shown, read from your resume."
    >
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <q-input
                v-for="field in fields"
                :key="field.key"
                v-model="form[field.key]"
                :label="field.label"
                :placeholder="preferences.application_profile_from_resume?.[field.key] ?? ''"
                stack-label
                outlined
                dense
                :error="!!errors[`application_profile.${field.key}`]"
                :error-message="errors[`application_profile.${field.key}`]?.[0]"
            />
        </div>
        <div class="flex flex-nowrap! items-center gap-3">
            <q-btn unelevated no-caps color="accent" label="Save details" :loading="saving" @click="save" />
            <slot name="status" />
        </div>
    </Card>
</template>
