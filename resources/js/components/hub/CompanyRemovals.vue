<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { timeAgo } from '@/lib/format';
import { destroy } from '@/routes/companies/removals';

export type CompanyRemoval = {
    id: number;
    name: string;
    username: string | null;
    removed_at: string | null;
};

// Drivers removed from the company (#7475): they can't rejoin until someone lets them.
defineProps<{
    slug: string;
    removals: CompanyRemoval[];
}>();
</script>

<template>
    <section v-if="removals.length > 0" id="removals" class="space-y-4">
        <div>
            <h2 class="font-semibold">Removed drivers</h2>
            <p class="text-sm text-muted-foreground">
                They can't join again with an invite link or the Join button
                until you let them back in or accept their application.
            </p>
        </div>
        <ul class="divide-y rounded-md border" data-test="removals">
            <li
                v-for="removal in removals"
                :key="removal.id"
                class="flex flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2 text-sm"
                data-test="removal"
            >
                <span class="flex-1">
                    {{ removal.name }}
                    <span class="text-muted-foreground"
                        >· removed {{ timeAgo(removal.removed_at) }}</span
                    >
                </span>
                <Form
                    v-bind="destroy.form([slug, removal.id])"
                    :options="{ preserveScroll: true }"
                    v-slot="{ processing }"
                >
                    <Button
                        size="sm"
                        variant="outline"
                        :disabled="processing"
                        :aria-label="`Let ${removal.name} back in`"
                        >Let back in</Button
                    >
                </Form>
            </li>
        </ul>
    </section>
</template>
