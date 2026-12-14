<script setup lang="ts">
import { computed } from 'vue';

import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';

const WINDOW_OPTIONS = [0, 5, 10, 15, 30] as const;

const props = defineProps<{
    windowMinutes: number;
}>();

const emit = defineEmits<{
    change: [windowMinutes: number];
}>();

const selectedValue = computed({
    get: (): string => String(props.windowMinutes),
    set: (value: string): void => {
        const parsed = Number(value);

        if (Number.isFinite(parsed) && parsed !== props.windowMinutes) {
            emit('change', parsed);
        }
    },
});

const options = computed((): number[] => {
    if ((WINDOW_OPTIONS as readonly number[]).includes(props.windowMinutes)) {
        return [...WINDOW_OPTIONS];
    }

    return [...WINDOW_OPTIONS, props.windowMinutes].sort((a, b) => a - b);
});

const optionLabel = (
    minutes: number,
    translate: (key: string, params?: Record<string, string>) => string,
): string => {
    if (minutes === 0) {
        return translate('channels.settings_page.window_exact');
    }

    return translate('channels.settings_page.window_minutes', {
        minutes: String(minutes),
    });
};
</script>

<template>
    <section
        class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between"
    >
        <div class="min-w-0">
            <h2 class="text-base leading-5 font-emphasis text-foreground">
                {{ $t('channels.settings_page.window_title') }}
            </h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('channels.settings_page.window_description') }}
            </p>
        </div>
        <div class="min-w-0 shrink-0">
            <Select v-model="selectedValue">
                <SelectTrigger
                    class="h-10 min-w-44 gap-2 rounded-lg border-border-strong bg-transparent px-4 font-medium transition-control hover:bg-accent data-[state=open]:bg-accent"
                    data-testid="channel-posting-window"
                >
                    <SelectValue>
                        {{ optionLabel(windowMinutes, $t) }}
                    </SelectValue>
                </SelectTrigger>
                <SelectContent>
                    <SelectItem
                        v-for="minutes in options"
                        :key="minutes"
                        :value="String(minutes)"
                        :data-testid="`channel-posting-window-${minutes}`"
                    >
                        {{ optionLabel(minutes, $t) }}
                    </SelectItem>
                </SelectContent>
            </Select>
        </div>
    </section>
</template>
