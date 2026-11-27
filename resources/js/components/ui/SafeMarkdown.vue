<script setup lang="ts">
import { computed } from 'vue';

import { renderMarkdown } from '@/utils/markdown';

/**
 * An assistant reply, rendered from Markdown.
 *
 * The rendering itself lives in `@/utils/markdown`, which escapes the text
 * before it decorates it, so binding the result with `v-html` here cannot
 * introduce a tag the renderer did not write. This component exists so both the
 * floating panel and the full screen share one renderer rather than each
 * deciding for itself what an answer is allowed to contain.
 */
const props = defineProps<{ content: string }>();

const html = computed(() => renderMarkdown(props.content));
</script>

<template>
    <!-- eslint-disable-next-line vue/no-v-html -- content is HTML-escaped by renderMarkdown before any tag is added -->
    <div class="cdh-markdown" v-html="html" />
</template>

<style scoped>
.cdh-markdown {
    overflow-wrap: anywhere;
}

.cdh-markdown :deep(p) {
    margin: 0 0 0.5em;
}

.cdh-markdown :deep(p:last-child) {
    margin-bottom: 0;
}

.cdh-markdown :deep(h1) {
    margin: 0.75em 0 0.35em;
    font-size: 1.15em;
    font-weight: 700;
    line-height: 1.3;
}

.cdh-markdown :deep(h2) {
    margin: 0.75em 0 0.35em;
    font-size: 1.07em;
    font-weight: 700;
    line-height: 1.3;
}

.cdh-markdown :deep(h3),
.cdh-markdown :deep(h4),
.cdh-markdown :deep(h5),
.cdh-markdown :deep(h6) {
    margin: 0.65em 0 0.3em;
    font-size: 1em;
    font-weight: 600;
    line-height: 1.35;
}

.cdh-markdown :deep(> :first-child) {
    margin-top: 0;
}

.cdh-markdown :deep(> :last-child) {
    margin-bottom: 0;
}

.cdh-markdown :deep(ul),
.cdh-markdown :deep(ol) {
    margin: 0.35em 0 0.5em;
    padding-left: 1.25em;
}

.cdh-markdown :deep(li) {
    margin: 0.18em 0;
}

.cdh-markdown :deep(a) {
    color: var(--cdh-link, #0273c7);
    text-decoration: underline;
    text-underline-offset: 2px;
    overflow-wrap: anywhere;
}

.cdh-markdown :deep(a:hover) {
    color: var(--cdh-link-hover, #0367bb);
}

.cdh-markdown :deep(code) {
    font-family: var(--cdh-font-mono);
    font-size: 0.875em;
    background: var(--cdh-surface-sunken, #eef2f7);
    border-radius: var(--cdh-radius-sm, 5px);
    padding: 0.1em 0.35em;
}

.cdh-markdown :deep(pre) {
    margin: 0.55em 0;
    padding: 0.7em 0.85em;
    font-size: 0.875em;
    background: var(--cdh-surface-sunken, #eef2f7);
    border: 1px solid var(--cdh-border, #e1e7ef);
    border-radius: var(--cdh-radius, 8px);
    overflow-x: auto;
}

.cdh-markdown :deep(pre code) {
    font-size: 1em;
    background: transparent;
    padding: 0;
}

.cdh-markdown :deep(blockquote) {
    margin: 0.5em 0;
    padding: 0.25em 0.75em;
    border-left: 3px solid var(--cdh-primary-interactive, #0273c7);
    background: var(--cdh-surface-muted, #f8fafc);
    border-radius: 0 var(--cdh-radius-sm, 5px) var(--cdh-radius-sm, 5px) 0;
}

.cdh-markdown :deep(hr) {
    border: 0;
    border-top: 1px solid var(--cdh-border, #e1e7ef);
    margin: 0.75em 0;
}

.cdh-markdown :deep(table) {
    display: block;
    width: 100%;
    max-width: 100%;
    overflow-x: auto;
    border-collapse: collapse;
    margin: 0.6em 0;
    font-size: 0.9em;
}

.cdh-markdown :deep(th),
.cdh-markdown :deep(td) {
    border: 1px solid var(--cdh-border, #e1e7ef);
    padding: 0.4em 0.65em;
    text-align: left;
    vertical-align: top;
}

.cdh-markdown :deep(th) {
    font-weight: 600;
    background: var(--cdh-surface-muted, #f8fafc);
    white-space: nowrap;
}

.cdh-markdown :deep(ul ul),
.cdh-markdown :deep(ul ol),
.cdh-markdown :deep(ol ul),
.cdh-markdown :deep(ol ol) {
    margin: 0.15em 0;
}
</style>
