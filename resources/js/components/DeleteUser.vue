<script setup lang="ts">
import { Form, Link } from '@inertiajs/vue3';
import { useTemplateRef } from 'vue';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { show as companyPage } from '@/routes/companies';

/** The company this driver owns, and how many others are in it (#7443). */
type OwnedCompany = { name: string; slug: string; others: number };

withDefaults(
    defineProps<{
        hasPassword?: boolean;
        ownedCompany?: OwnedCompany | null;
    }>(),
    { hasPassword: true, ownedCompany: null },
);

const passwordInput = useTemplateRef('passwordInput');
</script>

<template>
    <div class="space-y-6">
        <Heading
            variant="small"
            title="Delete account"
            description="Delete your account and all of its resources"
        />
        <p
            v-if="ownedCompany && ownedCompany.others > 0"
            class="rounded-lg border p-4 text-sm"
            data-test="hand-over-first"
        >
            You own
            <Link :href="companyPage(ownedCompany.slug)" class="underline">{{
                ownedCompany.name
            }}</Link
            >, and other drivers are in it. Make one of them the owner, or
            delete the company, before you delete your account.
        </p>
        <div
            v-else
            class="space-y-4 rounded-lg border border-red-100 bg-red-50 p-4 dark:border-red-200/10 dark:bg-red-700/10"
        >
            <div class="relative space-y-0.5 text-red-600 dark:text-red-100">
                <p class="font-medium">Warning</p>
                <p class="text-sm">
                    Please proceed with caution, this cannot be undone.
                </p>
            </div>
            <Dialog>
                <DialogTrigger as-child>
                    <Button variant="destructive" data-test="delete-user-button"
                        >Delete account</Button
                    >
                </DialogTrigger>
                <DialogContent>
                    <Form
                        v-bind="ProfileController.destroy.form()"
                        reset-on-success
                        @error="() => passwordInput?.focus()"
                        :options="{
                            preserveScroll: true,
                        }"
                        class="space-y-6"
                        v-slot="{ errors, processing, reset, clearErrors }"
                    >
                        <DialogHeader class="space-y-3">
                            <DialogTitle
                                >Are you sure you want to delete your
                                account?</DialogTitle
                            >
                            <DialogDescription>
                                Once your account is deleted, all of its
                                resources and data will also be permanently
                                deleted.
                                <strong
                                    v-if="ownedCompany"
                                    class="text-foreground"
                                    data-test="company-goes-too"
                                    >Your company {{ ownedCompany.name }} is
                                    deleted too: you are its only
                                    member.</strong
                                >
                                <template v-if="hasPassword">
                                    Please enter your password to confirm you
                                    would like to permanently delete your
                                    account.
                                </template>
                                <template v-else>
                                    You signed up with Steam, so if you haven't
                                    confirmed it's you in the last few hours
                                    we'll ask you to confirm with Steam first.
                                </template>
                            </DialogDescription>
                        </DialogHeader>

                        <div v-if="hasPassword" class="grid gap-2">
                            <Label for="password" class="sr-only"
                                >Password</Label
                            >
                            <PasswordInput
                                id="password"
                                name="password"
                                ref="passwordInput"
                                placeholder="Password"
                            />
                            <InputError :message="errors.password" />
                        </div>

                        <DialogFooter class="gap-2">
                            <DialogClose as-child>
                                <Button
                                    variant="secondary"
                                    @click="
                                        () => {
                                            clearErrors();
                                            reset();
                                        }
                                    "
                                >
                                    Cancel
                                </Button>
                            </DialogClose>

                            <Button
                                type="submit"
                                variant="destructive"
                                :disabled="processing"
                                data-test="confirm-delete-user-button"
                            >
                                Delete account
                            </Button>
                        </DialogFooter>
                    </Form>
                </DialogContent>
            </Dialog>
        </div>
    </div>
</template>
