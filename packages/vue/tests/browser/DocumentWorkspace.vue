<script setup>
import { nextTick, ref, watch } from 'vue'
import { VaulterDocumentNode, VaulterNodeList, useVaulterI18n } from '@vaulter/vue'

// This small host edits one plain paragraph. Applications with rich documents
// supply a schema-aware editor and comparison view in the same slot.
const props = defineProps({ node: { type: Object, required: true } })
const { locale } = useVaulterI18n()
const ru = locale === 'ru'
const list = ref(null)
const opened = ref(false)
const visible = ref(false)
const editor = ref(null)

// Read permissions from the current host snapshot. A different node or loss of view
// ends this editing session, even if the same node later becomes visible again.
watch([() => props.node.id, () => props.node.abilities.view], () => {
  opened.value = false
  visible.value = false
})

function open() {
  if (!props.node.abilities.view) return
  opened.value = true
  visible.value = true
  nextTick(() => editor.value?.focus())
}

async function back() {
  visible.value = false
  await nextTick()
  list.value.focusNode(props.node.id)
}

function saveNow(save) {
  // The Save button disappears on success or conflict.
  editor.value.focus()
  void save().catch(() => {}) // The shell announces the error or conflict.
}

function paragraph(body) {
  const [block] = body.content
  const [leaf] = block?.content ?? []
  if (body.content.length !== 1 || block.type !== 'paragraph' || block.content?.length > 1
      || (leaf && (leaf.type !== 'text' || leaf.marks?.length))) return null
  return leaf?.text ?? ''
}

function replaceText(body, text) {
  const block = body.content[0]
  const leaf = { ...block.content?.[0], type: 'text', text }
  return { ...body, content: [{ ...block, content: text ? [leaf] : [] }] }
}
</script>

<template>
  <VaulterNodeList v-show="!visible" ref="list" :nodes="node.abilities.view ? [node] : []" :actions="[]"
    :label="ru ? 'Документы' : 'Documents'" @open="open" />

  <section v-if="opened" v-show="visible" @keydown.esc.prevent="back">
    <VaulterDocumentNode :node="node" :collaboration="false"
      @ready="nextTick(() => visible && editor?.focus())">
      <template #default="{ content, readonly, setContent, save, saveState, dirty, conflict, head }">
        <label v-if="content && paragraph(content) !== null">
          {{ ru ? 'Мой вариант' : 'My version' }}
          <textarea ref="editor" :value="paragraph(content)" :readonly="readonly"
            @input="setContent(replaceText(content, $event.target.value))" />
        </label>
        <p v-else-if="content">{{ ru ? 'Откройте в полном редакторе' : 'Open in the full editor' }}</p>
        <button v-if="dirty && head && !conflict && !readonly" type="button" :disabled="saveState === 'saving'" @click="saveNow(save)">
          {{ ru ? 'Сохранить' : 'Save' }}
        </button>
        <label v-if="conflict && head">
          {{ ru ? 'Версия на сервере' : 'Server version' }}
          <textarea readonly :value="paragraph(head.content) ?? JSON.stringify(head.content)" />
        </label>
      </template>
    </VaulterDocumentNode>
    <button type="button" @click="back">{{ ru ? 'К документам' : 'Back to documents' }}</button>
  </section>
</template>

<style scoped>
textarea { display: block; max-inline-size: 100%; box-sizing: border-box; }
</style>
