import { onBeforeUnmount, ref } from 'vue';

import { useAuthStore } from '@/stores/auth';
import { useRealtimeStore } from '@/stores/realtime';

export interface AiProgressStep {
    stage: string;
    label: string;
    step: number;
}

/**
 * Live stage updates for an active AI assistant turn over Laravel Reverb.
 *
 * Purely progressive enhancement: if Reverb is unavailable (or inside unit
 * tests), the composable silently stays empty and the UI falls back to a
 * polite generic progress sentence.
 */
export function useAiProgress() {
    const auth = useAuthStore();
    const realtime = useRealtimeStore();

    const steps = ref<AiProgressStep[]>([]);
    let channelName: string | null = null;
    let listening = false;

    function reset(): void {
        steps.value = [];
    }

    function onProgress(payload: unknown): void {
        if (typeof payload !== 'object' || payload === null) {
            return;
        }

        const record = payload as { stage?: unknown; label?: unknown; step?: unknown };
        const label = typeof record.label === 'string' ? record.label.trim() : '';

        if (label === '') {
            return;
        }

        const stage = typeof record.stage === 'string' ? record.stage : 'working';
        const step = typeof record.step === 'number' ? record.step : steps.value.length + 1;

        const last = steps.value[steps.value.length - 1];
        if (last && last.label === label) {
            return;
        }

        steps.value = [...steps.value.slice(-4), { stage, label, step }];
    }

    async function subscribe(): Promise<void> {
        const userId = auth.user?.id;

        if (userId === undefined || listening) {
            return;
        }

        const channel = `App.Models.User.${userId}`;
        listening = true;

        try {
            await realtime.initialize();

            realtime.joinPrivateChannel(channel, {
                '.ai.turn.progress': onProgress,
            });

            channelName = channel;
        } catch {
            listening = false;
        }
    }

    function unsubscribe(): void {
        if (channelName !== null) {
            realtime.leaveChannel(channelName);
            channelName = null;
        }

        listening = false;
    }

    onBeforeUnmount(unsubscribe);

    return {
        steps,
        reset,
        subscribe,
        unsubscribe,
    };
}
