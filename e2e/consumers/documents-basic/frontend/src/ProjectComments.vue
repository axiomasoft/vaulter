<script setup lang="ts">
import { ref } from 'vue'
import { useVaulterClient, VaulterCommentsPanel } from '@vaulter/vue'

const props = defineProps<{ nodeId: string }>()
const client = useVaulterClient()
const panel = ref<InstanceType<typeof VaulterCommentsPanel>>()
const message = ref('')
const parent = ref<string | null>(null)
const busy = ref(false)
const failed = ref(false)

async function send(): Promise<void> {
  if (busy.value || !message.value.trim()) return
  busy.value = true
  failed.value = false
  try {
    await client.comments.add(props.nodeId, { body: message.value.trim(), parentId: parent.value })
    message.value = ''
    parent.value = null
    await panel.value?.list()
  } catch {
    failed.value = true
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <section aria-label="Discussion">
    <VaulterCommentsPanel ref="panel" :node-id="nodeId">
      <template #item="{ comment }">
        <span>{{ comment.body }}</span>
        <button v-if="!comment.parent_id" type="button" @click="parent = comment.id">Reply</button>
      </template>
    </VaulterCommentsPanel>
    <form @submit.prevent="send">
      <button v-if="parent" type="button" @click="parent = null">Cancel reply</button>
      <label>Comment <textarea v-model="message" :disabled="busy" required /></label>
      <button type="submit" :disabled="busy || !message.trim()">Send</button>
      <p v-if="failed" role="alert">Could not confirm submission. Check the discussion before retrying.</p>
    </form>
  </section>
</template>
