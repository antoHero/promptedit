<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted } from 'vue';

type Item = {
    id: string;
    prompt: string;
    size: string;
    quality: string;
    reference_count: number;
    status: 'pending' | 'queued' | 'processing' | 'succeeded' | 'failed';
    estimate: { min: string; expected: string; max: string };
    charged: string | null;
    charged_exact: string | null;
    image_url: string | null;
    image_expired: boolean;
    error_message: string | null;
    created_at: string;
};

const props = defineProps<{
    generations: { data: Item[]; prev_page_url: string | null; next_page_url: string | null };
    has_active: boolean;
}>();

const labels: Record<Item['status'], string> = {
    pending: 'Submitting',
    queued: 'Queued',
    processing: 'Generating',
    succeeded: 'Done',
    failed: 'Failed',
};

const badge: Record<Item['status'], string> = {
    pending: 'bg-gray-200 text-gray-800',
    queued: 'bg-gray-200 text-gray-800',
    processing: 'bg-blue-100 text-blue-800',
    succeeded: 'bg-green-100 text-green-800',
    failed: 'bg-red-100 text-red-800',
};

// Keep the list fresh while anything is still running; stop polling once everything is final.
let poll: ReturnType<typeof setInterval> | undefined;

onMounted(() => {
    poll = setInterval(() => {
        if (props.has_active) {
            router.reload({ only: ['generations', 'has_active'] });
        }
    }, 3000);
});

onBeforeUnmount(() => clearInterval(poll));
</script>

<template>
    <Head title="Generations" />

    <div>
        <div class="mx-auto max-w-3xl space-y-4 p-6">
            <div class="flex items-center justify-between">
                <h1 class="text-xl font-semibold">Your generations</h1>
                <Link href="/generations/create" class="rounded-md bg-black px-3 py-2 text-sm text-white dark:bg-white dark:text-black">
                    New generation
                </Link>
            </div>

            <p v-if="generations.data.length === 0" class="text-muted-foreground">Nothing yet. Create your first generation.</p>

            <article v-for="item in generations.data" :key="item.id" class="space-y-2 rounded-md border p-4">
                <div class="flex items-start justify-between gap-3">
                    <p class="line-clamp-2 font-medium">{{ item.prompt }}</p>
                    <span class="shrink-0 rounded-full px-2 py-0.5 text-xs" :class="badge[item.status]">{{ labels[item.status] }}</span>
                </div>

                <p class="text-xs text-muted-foreground">
                    {{ item.size }} · {{ item.quality }}
                    <template v-if="item.reference_count"> · {{ item.reference_count }} reference image(s)</template>
                    · {{ new Date(item.created_at).toLocaleString() }}
                </p>

                <p class="text-sm">
                    <template v-if="item.status === 'succeeded'">
                        Charged <strong :title="'$' + item.charged_exact">${{ item.charged }}</strong>
                    </template>
                    <template v-else-if="item.status === 'failed'">Not charged</template>
                    <template v-else>Estimated ${{ item.estimate.min }} to ${{ item.estimate.max }}</template>
                </p>

                <p v-if="item.status === 'failed' && item.error_message" class="text-sm text-red-700">{{ item.error_message }}</p>

                <img v-if="item.image_url" :src="item.image_url" :alt="item.prompt" loading="lazy" class="w-full rounded-md" />
                <p v-else-if="item.image_expired" class="text-xs text-muted-foreground">The image link has expired (links last 24 hours).</p>
            </article>

            <nav class="flex justify-between text-sm">
                <Link v-if="generations.prev_page_url" :href="generations.prev_page_url">Newer</Link>
                <span v-else />
                <Link v-if="generations.next_page_url" :href="generations.next_page_url">Older</Link>
            </nav>
        </div>
    </div>
</template>
