<script setup lang="ts">
import { computed, ref } from 'vue'
import { VaulterDrive, VaulterSharedWithMe, VaulterViewer, type Node } from '@vaulter/vue'
import ProjectComments from './ProjectComments.vue'

const props = defineProps<{
  driveId: string | null
  projectId: string | null
}>()

interface Project {
  driveId: string | null
  memo: { status: string, template?: string }
  estimate: { status: string }
}

const project = ref<Project | null>(null)
const activeDrive = computed(() => project.value ? project.value.driveId : props.driveId)
const busy = ref(false)
const failed = ref(false)
const opened = ref<Node | null>(null)

async function enterProject(): Promise<void> {
  if (!props.projectId || busy.value) return
  busy.value = true
  failed.value = false
  try {
    const response = await fetch('/projects/' + encodeURIComponent(props.projectId) + '/open', {
      method: 'POST',
      headers: { Accept: 'application/json' },
    })
    if (!response.ok) throw new Error('Could not open project')
    project.value = await response.json()
  } catch {
    failed.value = true
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div v-if="projectId && !project">
    <button type="button" :disabled="busy" @click="enterProject">Open project</button>
    <p v-if="failed" role="alert">Could not open the project.</p>
  </div>
  <div v-else-if="opened" class="document-open" :data-open-node="opened.id">
    <button type="button" @click="opened = null">Back to list</button>
    <VaulterViewer :node="opened" />
    <ProjectComments v-if="project && opened.abilities.comment" :node-id="opened.id" />
  </div>
  <VaulterSharedWithMe v-else-if="project && !project.driveId" :actions="[]" @open-node="opened = $event" />
  <div v-else-if="activeDrive">
    <template v-if="project">
      <p v-if="project.memo.status === 'ready'">Project memo · template {{ project.memo.template }}</p>
      <p v-else role="alert">Project memo unavailable</p>
      <p v-if="project.estimate.status === 'optional'">Estimate unavailable without Sheets</p>
    </template>
    <VaulterDrive :drive-id="activeDrive" @open-node="opened = $event" />
  </div>
</template>
