import { createApp } from 'vue'
import { createVaulterClient, VaulterPlugin } from '@vaulter/vue'
import DocumentList from './DocumentList.vue'
import TextDocument from './TextDocument.vue'
import './style.css'

const params = new URL(location.href).searchParams
const driveId = params.get('drive')
const projectId = params.get('project')
if (!driveId && !projectId) {
  throw new Error('The documents-basic page needs ?drive= or ?project=')
}

const client = createVaulterClient()
createApp(DocumentList, { driveId, projectId })
  .use(VaulterPlugin, {
    client,
    viewers: {
      'vaulter/tiptap': TextDocument,
    },
  })
  .mount('#app')
