<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';

// Read once: the form keeps its label when it comes back with an error (#8704).
const label = usePage().props.signupLabel;
</script>

<template>
    <input v-if="label" type="hidden" name="from" :value="label" />
</template>
