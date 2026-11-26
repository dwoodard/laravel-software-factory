<script setup lang="ts">
import { Form, Head, useForm, usePage } from '@inertiajs/vue3';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import DeleteUser from '@/components/DeleteUser.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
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

const page = usePage();
const user = computed(() => page.props.auth.user);

type NotificationSettings = {
    channel: 'none' | 'ntfy';
    ntfy_topic: string;
    quiet_start: string;
    quiet_end: string;
    timezone: string;
};
const notifications = useForm({
    ...(page.props.notifications as NotificationSettings),
});
const saveNotifications = () =>
    notifications.patch('/settings/notifications', { preserveScroll: true });
</script>

<template>
    <Head title="Profile settings" />

    <h1 class="sr-only">Profile settings</h1>

    <div class="flex flex-col space-y-6">
        <Heading
            variant="small"
            title="Profile"
            description="Update your name and email address"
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
                <Label for="email">Email address</Label>
                <Input
                    id="email"
                    type="email"
                    class="mt-1 block w-full"
                    name="email"
                    :default-value="user.email"
                    required
                    autocomplete="username"
                    placeholder="Email address"
                />
                <InputError class="mt-2" :message="errors.email" />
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
                    class="mt-2 text-sm font-medium text-green-600"
                >
                    A new verification link has been sent to your email address.
                </div>
            </div>

            <div class="flex items-center gap-4">
                <Button :disabled="processing" data-test="update-profile-button"
                    >Save</Button
                >
            </div>
        </Form>
    </div>

    <div class="mt-10 flex flex-col space-y-6">
        <Heading
            variant="small"
            title="Notifications"
            description="Where the factory tells you that something waits for you: a spec to approve, a change to review, a question, a run stopped by a limit. At most one every 15 minutes, never in your quiet hours."
        />
        <form class="space-y-4" @submit.prevent="saveNotifications">
            <div class="grid gap-2">
                <Label for="channel">Channel</Label>
                <select
                    id="channel"
                    v-model="notifications.channel"
                    class="rounded-md border bg-background px-2 py-1"
                >
                    <option value="none">None</option>
                    <option value="ntfy">ntfy (a push to your phone)</option>
                </select>
            </div>
            <div v-if="notifications.channel === 'ntfy'" class="grid gap-2">
                <Label for="ntfy_topic">ntfy topic</Label>
                <Input
                    id="ntfy_topic"
                    v-model="notifications.ntfy_topic"
                    autocomplete="off"
                    placeholder="At least 16 random letters and numbers"
                />
                <p class="text-xs text-muted-foreground">
                    Anyone who knows the topic can read it, and each
                    notification carries a sign-in link, so make it long and
                    random. Subscribe to it in the ntfy app.
                </p>
                <InputError :message="notifications.errors.ntfy_topic" />
            </div>
            <div class="grid grid-cols-3 gap-3">
                <div class="grid gap-2">
                    <Label for="quiet_start">Quiet from</Label>
                    <Input
                        id="quiet_start"
                        v-model="notifications.quiet_start"
                        type="time"
                    />
                </div>
                <div class="grid gap-2">
                    <Label for="quiet_end">Until</Label>
                    <Input
                        id="quiet_end"
                        v-model="notifications.quiet_end"
                        type="time"
                    />
                </div>
                <div class="grid gap-2">
                    <Label for="timezone">Time zone</Label>
                    <Input
                        id="timezone"
                        v-model="notifications.timezone"
                        placeholder="America/Denver"
                    />
                    <InputError :message="notifications.errors.timezone" />
                </div>
            </div>
            <Button :disabled="notifications.processing"
                >Save notifications</Button
            >
        </form>
    </div>

    <DeleteUser />
</template>
