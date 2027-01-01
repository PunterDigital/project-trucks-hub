<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { store } from '@/routes/signup-question';

// #8704: once, straight after sign-up. Skip sends the form without an answer.
defineProps<{ options: { value: string; label: string }[] }>();

defineOptions({
    layout: { title: 'How did you hear about us? (optional)' },
});
</script>

<template>
    <Head title="How did you hear about us?" />

    <Form
        v-bind="store.form()"
        v-slot="{ errors, processing }"
        class="flex flex-col gap-6"
        data-test="signup-question"
    >
        <fieldset class="grid gap-2">
            <legend class="sr-only">
                How did you hear about us? (optional)
            </legend>
            <label
                v-for="option in options"
                :key="option.value"
                class="flex cursor-pointer items-center gap-3 rounded-md border px-3 py-2 text-sm has-checked:border-primary has-checked:bg-accent"
            >
                <input
                    type="radio"
                    name="answer"
                    :value="option.value"
                    required
                    class="size-4 accent-primary"
                />
                {{ option.label }}
            </label>
            <InputError :message="errors.answer" />
        </fieldset>
        <Button type="submit" class="w-full" :disabled="processing"
            >Save</Button
        >
    </Form>
    <Form v-bind="store.form()" v-slot="{ processing }" class="mt-2">
        <Button
            type="submit"
            variant="outline"
            class="w-full"
            :disabled="processing"
            data-test="skip-signup-question"
            >Skip</Button
        >
    </Form>
</template>
