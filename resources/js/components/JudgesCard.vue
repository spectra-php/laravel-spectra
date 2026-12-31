<script setup lang="ts">
import { useHelpers } from '@/composables/useHelpers';
import DocsLink from '@/components/DocsLink.vue';
import Money from '@/components/Money.vue';
import type { JudgeSummary } from '@/types/api';

// The Evals screen's Judges card: each judge from spectra.judges, what it did
// and spent today, and why it isn't grading. Judges are set up in the config.
withDefaults(defineProps<{
    judges?: JudgeSummary[];
    error?: string | null;
}>(), {
    judges: () => [],
    error: null,
});

const { formatNumber } = useHelpers();

const state = (judge: JudgeSummary) => {
    if (judge.unavailable_reason) return { label: 'Not running', badge: 'badge-danger' };
    if (judge.has_reached_limit) return { label: 'Limit reached', badge: 'badge-warning' };
    if (judge.sample === 0) return { label: 'Not sampling', badge: 'badge-secondary' };

    return { label: 'Grading', badge: 'badge-success' };
};

const share = (judge: JudgeSummary) => (judge.sample === 0 ? 'By command only' : `${Number((judge.sample * 100).toFixed(2))}% of traces`);

const filters = (judge: JudgeSummary) => Object.entries(judge.filter).map(([key, value]) => `${key}: ${Array.isArray(value) ? value.join(', ') : value}`);
</script>

<template>
    <div class="card overflow-hidden">
        <div class="card-header">
            <div>
                <div class="flex items-center gap-2">
                    <h3>Judges</h3>
                    <DocsLink page="judges" />
                </div>
                <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">Models that grade your live answers, set up in <code class="font-mono">spectra.judges</code></p>
            </div>
        </div>
        <p v-if="error" class="px-5 py-4 text-sm text-red-600 dark:text-red-400">{{ error }}</p>
        <div v-else class="overflow-x-auto">
            <table class="table">
                <thead>
                    <tr>
                        <th>Judge</th>
                        <th>Score</th>
                        <th>Grades</th>
                        <th class="text-right">Today</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="judge in judges" :key="judge.name">
                        <td class="max-w-xs">
                            <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <span class="font-medium text-gray-900 dark:text-white">{{ judge.name }}</span>
                                <span class="badge" :class="state(judge).badge">{{ state(judge).label }}</span>
                            </div>
                            <div class="mt-0.5 font-mono text-xs text-gray-500 dark:text-gray-400">{{ judge.model }}</div>
                            <p class="mt-1 whitespace-normal text-xs text-gray-500 dark:text-gray-400">{{ judge.question }}</p>
                            <p v-if="judge.unavailable_reason" class="mt-1 whitespace-normal text-xs text-red-600 dark:text-red-400">{{ judge.unavailable_reason }}</p>
                        </td>
                        <td class="font-mono text-xs">{{ judge.score }}</td>
                        <td>
                            <div>{{ share(judge) }}</div>
                            <div v-for="filter in filters(judge)" :key="filter" class="mt-0.5 font-mono text-xs text-gray-500 dark:text-gray-400">{{ filter }}</div>
                        </td>
                        <td class="text-right tabular-nums">
                            <div class="whitespace-nowrap"><Money :cents="judge.spent_today_in_cents" /> <span class="text-gray-500 dark:text-gray-400">of <Money :cents="judge.daily_limit_in_cents" /></span></div>
                            <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ formatNumber(judge.calls_today) }} {{ judge.calls_today === 1 ? 'call' : 'calls' }}</div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
