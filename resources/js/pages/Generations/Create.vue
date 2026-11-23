<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';

type Estimate = { currency: string; min: string; expected: string; max: string };

defineProps<{ sizes: string[]; qualities: string[] }>();

const MAX_PROMPT = 4000;
const MAX_REFERENCES = 4;

const form = useForm({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [] as string[],
});

// Code points, like Pixelforge and PHP's mb_strlen (emoji count as one, not two).
const promptLength = computed(() => [...form.prompt].length);

const cleanReferences = () => form.reference_images.map((url) => url.trim()).filter(Boolean);

// ---- estimate: fetched when the user clicks the button -----------------------------------------

const estimate = ref<Estimate | null>(null);
const estimatedFor = ref<string | null>(null); // the inputs the estimate was fetched for
const estimating = ref(false);
const estimateUnavailable = ref(false);

// A fingerprint of everything that affects the price.
const inputKey = computed(() => JSON.stringify([form.prompt, form.size, form.quality, cleanReferences()]));

// True only while the estimate on screen still matches what is in the form.
const isCurrent = computed(() => estimate.value !== null && estimatedFor.value === inputKey.value);

const canEstimate = computed(() => !estimating.value && form.prompt.trim() !== '' && promptLength.value <= MAX_PROMPT);

let controller: AbortController | undefined;

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

async function getEstimate() {
    if (!canEstimate.value) return;

    controller?.abort();
    controller = new AbortController();

    const requestedFor = inputKey.value; // remember what we asked about, even if the user keeps editing
    estimating.value = true;
    estimateUnavailable.value = false;

    try {
        const response = await fetch('/generations/estimate', {
            method: 'POST',
            signal: controller.signal,
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify({
                prompt: form.prompt,
                size: form.size,
                quality: form.quality,
                reference_images: cleanReferences(),
            }),
        });

        if (response.ok) {
            form.clearErrors();
            estimate.value = await response.json();
            estimatedFor.value = requestedFor;
        } else if (response.status === 422) {
            // Same validation as submitting, shown next to the fields.
            const { errors = {} } = await response.json();
            const firstMessages = Object.fromEntries(Object.entries(errors).map(([field, messages]) => [field, (messages as string[])[0]]));

            form.clearErrors();
            form.setError(firstMessages as Parameters<typeof form.setError>[0]);
            estimate.value = null;
        } else {
            estimate.value = null;
            estimateUnavailable.value = true;
        }
    } catch (error) {
        if ((error as DOMException).name === 'AbortError') return;

        estimate.value = null;
        estimateUnavailable.value = true;
    } finally {
        estimating.value = false;
    }
}

onBeforeUnmount(() => controller?.abort());

// ---- submit ------------------------------------------------------------------------------------

function submit() {
    if (!isCurrent.value) return; // Enter in a field must not bypass the disabled button

    form.transform((data) => ({ ...data, reference_images: cleanReferences() })).post('/generations');
}

const referenceErrors = computed(() =>
    Object.entries(form.errors)
        .filter(([key]) => key.startsWith('reference_images'))
        .map(([, message]) => message),
);
</script>

<template>
    <Head title="New generation" />

    <div>
        <form class="mx-auto max-w-2xl space-y-6 p-6" @submit.prevent="submit">
            <div>
                <label for="prompt" class="mb-1 block text-sm font-medium">Prompt</label>
                <textarea id="prompt" v-model="form.prompt" rows="5" class="w-full rounded-md border bg-transparent p-2" />
                <div class="mt-1 flex justify-between text-xs">
                    <span class="text-red-600">{{ form.errors.prompt }}</span>
                    <span :class="promptLength > MAX_PROMPT ? 'text-red-600' : 'text-muted-foreground'">
                        {{ promptLength }} / {{ MAX_PROMPT }}
                    </span>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label for="size" class="mb-1 block text-sm font-medium">Size</label>
                    <select id="size" v-model="form.size" class="w-full rounded-md border bg-transparent p-2">
                        <option v-for="size in sizes" :key="size" :value="size">{{ size }}</option>
                    </select>
                    <p class="mt-1 text-xs text-red-600">{{ form.errors.size }}</p>
                </div>
                <div>
                    <label for="quality" class="mb-1 block text-sm font-medium">Quality</label>
                    <select id="quality" v-model="form.quality" class="w-full rounded-md border bg-transparent p-2">
                        <option v-for="quality in qualities" :key="quality" :value="quality">{{ quality }}</option>
                    </select>
                    <p class="mt-1 text-xs text-red-600">{{ form.errors.quality }}</p>
                </div>
            </div>

            <div>
                <span class="mb-1 block text-sm font-medium">Reference images (optional, up to {{ MAX_REFERENCES }})</span>
                <div v-for="(_, index) in form.reference_images" :key="index" class="mb-2 flex gap-2">
                    <input
                        v-model="form.reference_images[index]"
                        type="url"
                        placeholder="https://example.com/style.png"
                        class="w-full rounded-md border bg-transparent p-2"
                    />
                    <button type="button" class="px-2 text-sm" @click="form.reference_images.splice(index, 1)">Remove</button>
                </div>
                <button
                    v-if="form.reference_images.length < MAX_REFERENCES"
                    type="button"
                    class="text-sm underline"
                    @click="form.reference_images.push('')"
                >
                    Add a reference image
                </button>
                <p v-for="message in referenceErrors" :key="message" class="mt-1 text-xs text-red-600">{{ message }}</p>
            </div>

            <div class="space-y-3 rounded-md border p-3 text-sm">
                <div aria-live="polite">
                    <div v-if="estimate" :class="{ 'opacity-50': !isCurrent }">
                        Estimated cost <strong>${{ estimate.expected }}</strong>
                        <span class="text-muted-foreground"> (between ${{ estimate.min }} and ${{ estimate.max }})</span>
                        <p class="mt-1 text-xs text-muted-foreground">
                            You are charged the actual cost once the image is done. Failed generations are free.
                        </p>
                    </div>
                    <p v-if="estimate && !isCurrent" class="mt-1 text-xs text-amber-700">
                        You changed something since this estimate. Get a new estimate to continue.
                    </p>
                    <p v-else-if="estimateUnavailable" class="text-muted-foreground">
                        The estimate isn’t available right now. Please try again in a moment.
                    </p>
                    <p v-else-if="!estimate" class="text-muted-foreground">
                        Click “Get estimate” to see what this will cost before you generate.
                    </p>
                </div>

                <button
                    type="button"
                    :disabled="!canEstimate"
                    class="rounded-md border px-3 py-1.5 disabled:opacity-50"
                    @click="getEstimate"
                >
                    {{ estimating ? 'Calculating…' : estimate ? 'Update estimate' : 'Get estimate' }}
                </button>
            </div>

            <div>
                <button
                    type="submit"
                    :disabled="form.processing || !isCurrent"
                    class="rounded-md bg-black px-4 py-2 text-white disabled:opacity-50 dark:bg-white dark:text-black"
                >
                    Generate
                </button>
                <p v-if="!isCurrent" class="mt-1 text-xs text-muted-foreground">Get an up-to-date estimate to enable Generate.</p>
            </div>
        </form>
    </div>
</template>
