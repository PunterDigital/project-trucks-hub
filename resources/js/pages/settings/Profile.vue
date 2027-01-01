<script setup lang="ts">
import { Form, Head, usePage } from '@inertiajs/vue3';
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AvatarController from '@/actions/App/Http/Controllers/Settings/AvatarController';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import DeleteUser from '@/components/DeleteUser.vue';
import Heading from '@/components/Heading.vue';
import ImageUpload from '@/components/hub/ImageUpload.vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { edit } from '@/routes/profile';
import { send } from '@/routes/verification';

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'Profile settings',
                href: edit(),
            },
        ],
    },
});

defineProps<{
    ownedCompany?: { name: string; slug: string; others: number } | null;
    // null: no Steam account linked.
    showSteamProfile?: boolean | null;
}>();

const page = usePage();
// Settings pages are behind auth.
const user = computed(() => page.props.auth.user!);
const email = ref(user.value.email);
const emailChanged = computed(
    () => email.value.trim().toLowerCase() !== user.value.email.toLowerCase(),
);
</script>

<template>
    <Head title="Profile settings" />

    <h1 class="sr-only">Profile settings</h1>

    <div class="flex flex-col space-y-6">
        <Heading
            variant="small"
            title="Profile"
            description="Your name, username, email and who can see your profile"
        />

        <ImageUpload
            id="avatar"
            label="Profile picture"
            hint="PNG, JPEG or WebP, up to 2 MB. Cropped to a square."
            field="avatar"
            shape="round"
            :current="user.avatar ?? null"
            :store="AvatarController.store.form()"
            :remove="AvatarController.destroy.url()"
            remove-label="Remove picture"
        />

        <Form
            v-bind="ProfileController.update.form()"
            class="space-y-6"
            v-slot="{ errors, processing }"
        >
            <div class="grid gap-2">
                <Label for="name">Name</Label>
                <Input
                    id="name"
                    class="mt-1 block w-full"
                    name="name"
                    :default-value="user.name"
                    required
                    autocomplete="name"
                    placeholder="Full name"
                />
                <InputError class="mt-2" :message="errors.name" />
            </div>

            <div class="grid gap-2">
                <Label for="username">Username</Label>
                <Input
                    id="username"
                    class="mt-1 block w-full"
                    name="username"
                    :default-value="user.username ?? ''"
                    required
                    placeholder="big-rig-dave"
                />
                <p class="text-xs text-muted-foreground">
                    Your profile address: /drivers/{{
                        user.username ?? 'username'
                    }}
                </p>
                <InputError class="mt-2" :message="errors.username" />
            </div>

            <div class="grid gap-2">
                <Label for="email">Email address</Label>
                <Input
                    id="email"
                    type="email"
                    class="mt-1 block w-full"
                    name="email"
                    :default-value="user.email"
                    @update:model-value="email = String($event)"
                    required
                    autocomplete="username"
                    placeholder="Email address"
                />
                <p
                    v-if="emailChanged && page.props.hasPassword === false"
                    class="text-xs text-muted-foreground"
                >
                    If you haven't confirmed it's you in the last few hours,
                    we'll ask you to do that first.
                </p>
                <InputError class="mt-2" :message="errors.email" />
            </div>

            <div
                v-if="
                    page.props.hasPassword !== false &&
                    (emailChanged || errors.current_password)
                "
                class="grid gap-2"
            >
                <Label for="current_password">Current password</Label>
                <PasswordInput
                    id="current_password"
                    name="current_password"
                    class="mt-1 block w-full"
                    autocomplete="current-password"
                    placeholder="Current password"
                />
                <p class="text-xs text-muted-foreground">
                    Needed to change your email address. We'll tell your old
                    address about it.
                </p>
                <InputError :message="errors.current_password" />
            </div>

            <div v-if="page.props.mustVerifyEmail && !user.email_verified_at">
                <p class="-mt-4 text-sm text-muted-foreground">
                    Your email address is unverified.
                    <Link
                        :href="send()"
                        as="button"
                        class="text-foreground underline decoration-neutral-300 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! dark:decoration-neutral-500"
                    >
                        Click here to re-send the verification email.
                    </Link>
                </p>

                <div
                    v-if="page.props.status === 'verification-link-sent'"
                    class="mt-2 text-sm font-medium text-green-600 dark:text-green-400"
                >
                    A new verification link has been sent to your email address.
                </div>
            </div>

            <label class="flex items-start gap-3 rounded-lg border p-3">
                <input type="hidden" name="profile_private" value="0" />
                <input
                    type="checkbox"
                    name="profile_private"
                    value="1"
                    :checked="user.profile_private"
                    class="mt-1"
                    data-test="profile-private"
                />
                <span>
                    <span class="block text-sm font-medium"
                        >Private profile</span
                    >
                    <span class="block text-xs text-muted-foreground">
                        Only you and members of your company see your profile
                        and jobs. You leave the public feed and the driver
                        leaderboard; your jobs still count for your company.
                    </span>
                </span>
            </label>

            <label class="flex items-start gap-3 rounded-lg border p-3">
                <input type="hidden" name="show_on_map" value="0" />
                <input
                    type="checkbox"
                    name="show_on_map"
                    value="1"
                    :checked="page.props.showOnMap !== false"
                    class="mt-1"
                    data-test="show-on-map"
                />
                <span>
                    <span class="block text-sm font-medium"
                        >Show me on the live map</span
                    >
                    <span class="block text-xs text-muted-foreground">
                        While you drive, your truck appears on the Hub's live
                        map. Off: the Hub doesn't store your position at all.
                        Private profiles never appear either way.
                    </span>
                </span>
            </label>

            <label
                v-if="typeof showSteamProfile === 'boolean'"
                class="flex items-start gap-3 rounded-lg border p-3"
            >
                <input type="hidden" name="show_steam_profile" value="0" />
                <input
                    type="checkbox"
                    name="show_steam_profile"
                    value="1"
                    :checked="showSteamProfile"
                    class="mt-1"
                    data-test="show-steam-profile"
                />
                <span>
                    <span class="block text-sm font-medium"
                        >Show my Steam profile</span
                    >
                    <span class="block text-xs text-muted-foreground">
                        Your driver page links to your Steam profile for
                        everyone who can see the page. Off: other drivers
                        and visitors don't see your Steam account.
                    </span>
                </span>
            </label>

            <div class="flex items-center gap-4">
                <Button :disabled="processing" data-test="update-profile-button"
                    >Save</Button
                >
            </div>
        </Form>
    </div>

    <DeleteUser
        :has-password="page.props.hasPassword !== false"
        :owned-company="ownedCompany"
    />
</template>
