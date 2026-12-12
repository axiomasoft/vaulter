import { createApp, h, shallowRef } from 'vue'
import { VaulterPlugin } from '@vaulter/vue'
import example from '../../../../openapi/examples/node.json'
import DocumentWorkspace from './DocumentWorkspace.vue'

const locale = location.search.slice(1)
document.documentElement.lang = locale
const node = {
  ...example.body.data, id: '13', name: locale === 'ru' ? 'Записка' : 'Memo', kind: 'document',
  presentation: {
    handler: null, document_type: 'vaulter/rich-text', type_available: true,
    viewer: { key: 'vaulter/tiptap', props: {} },
    capabilities: { collaborative: false, editable: true, previewable: true, downloadable: false, thumbnailable: false },
  },
}
// Simulate the host replacing a node snapshot after an access or selection change.
const current = shallowRef(node)
window.replaceNode = (id, abilities) => {
  current.value = { ...node, id, abilities: { ...node.abilities, ...abilities } }
}
createApp({ render: () => h(DocumentWorkspace, { node: current.value }) })
  .use(VaulterPlugin, { i18n: { locale } }).mount('#app')
