import { readFileSync } from 'node:fs'
import { expect, test, type Locator, type Page } from '@playwright/test'

const origin = process.env.ORIGIN!
const fixture = JSON.parse(readFileSync(process.env.FIXTURE_FILE!, 'utf8'))
const projectUrl = origin + '/?project=' + fixture.projectId

async function tabTo(page: Page, target: Locator): Promise<void> {
  await expect(target).toBeVisible()
  for (let step = 0; step < 24; step++) {
    if (await target.evaluate(element => element === document.activeElement)) return
    await page.keyboard.press('Tab')
  }
  await expect(target).toBeFocused()
}

async function activate(page: Page, target: Locator): Promise<void> {
  await tabTo(page, target)
  await page.keyboard.press('Enter')
}

async function submitProject(page: Page) {
  await page.goto(projectUrl)
  const [response] = await Promise.all([
    page.waitForResponse(r => r.url() === origin + '/projects/' + fixture.projectId + '/open'),
    activate(page, page.getByRole('button', { name: 'Open project' })),
  ])
  return response
}

async function openMemo(page: Page, id: string): Promise<void> {
  const row = page.getByRole('option', { name: /Project memo/ })
  await expect(row).toHaveAttribute('data-node-id', id)
  await activate(page, row)
  await expect(page.locator('[data-editor-ready="true"]')).toBeVisible()
}

async function comment(page: Page, text: string) {
  await tabTo(page, page.getByRole('textbox', { name: 'Comment' }))
  await page.keyboard.insertText(text)
  const [response] = await Promise.all([
    page.waitForResponse(r => r.url().endsWith('/comments') && r.request().method() === 'POST'),
    activate(page, page.getByRole('button', { name: 'Send' })),
  ])
  expect(response.status()).toBe(201)
  await expect(page.getByText(text, { exact: true })).toBeVisible()
  return (await response.json()).data
}

test('open a project, save its memo and reply from Shared with me by keyboard', async ({ browser }) => {
  const actor = (email: string) => browser.newContext({
    extraHTTPHeaders: { Authorization: 'Basic ' + Buffer.from(email + ':' + fixture.password).toString('base64') },
  })
  const author = await actor(fixture.owner)
  const guest = await actor(fixture.reviewer)
  const outsider = await actor(fixture.reader)
  try {
    const outsiderPage = await outsider.newPage()
    const denied = await submitProject(outsiderPage)
    expect(denied.status()).toBe(403)
    await expect(outsiderPage.getByRole('alert')).toHaveText('Could not open the project.')
    const owner = await author.newPage()
    const reviewer = await guest.newPage()
    const [created, shared] = await Promise.all([submitProject(owner), submitProject(reviewer)])
    expect(created.status()).toBe(200)
    expect(shared.status()).toBe(200)
    const [opened, invited] = await Promise.all([created.json(), shared.json()])
    expect(opened.memo).toMatchObject({ status: 'ready', template: 'v1' })
    expect(opened.estimate.status).toBe('optional')
    expect(invited.driveId).toBeNull()
    await expect(owner.getByText('Project memo · template v1')).toBeVisible()
    await expect(owner.getByText('Estimate unavailable without Sheets')).toBeVisible()
    const id = opened.memo.node
    await openMemo(owner, id)
    const editor = owner.locator('.tiptap')
    const before = 'Review the estimate'
    const after = 'Approved total 41'
    await expect(editor).toHaveText(before)
    await tabTo(owner, editor)
    await owner.keyboard.press('ControlOrMeta+a')
    await owner.keyboard.insertText(after)
    const [saved] = await Promise.all([
      owner.waitForResponse(r => r.url().endsWith('/content') && r.request().method() === 'PUT'),
      activate(owner, owner.getByRole('button', { name: 'Save' })),
    ])
    expect(saved.status()).toBe(200)
    const question = await comment(owner, 'Is the total correct?')

    await expect(reviewer.getByRole('heading', { name: 'Shared with me' })).toBeVisible()
    await Promise.all([
      reviewer.waitForResponse(r => r.url().endsWith('/shared') && r.status() === 200),
      activate(reviewer, reviewer.getByRole('button', { name: 'Refresh shared items' })),
    ])
    await openMemo(reviewer, id)
    await expect(reviewer.locator('.tiptap')).toHaveText(after)
    await expect(reviewer.locator('.tiptap')).toHaveAttribute('contenteditable', 'false')
    await expect(reviewer.getByRole('button', { name: 'Save' })).toBeDisabled()
    await activate(reviewer, reviewer.getByRole('button', { name: 'Reply' }))
    const reply = await comment(reviewer, 'Confirmed')
    expect(reply.parent_id).toBe(question.id)
    expect(reply.node_id).toBe(id)

    for (const page of [owner, reviewer]) {
      await activate(page, page.getByRole('button', { name: 'Back to list' }))
      await openMemo(page, id)
      await page.reload()
      await activate(page, page.getByRole('button', { name: 'Open project' }))
      await openMemo(page, id)
      await expect(page.locator('.tiptap')).toHaveText(after)
      await expect(page.getByText('Confirmed', { exact: true })).toHaveCount(1)
      await expect(page.getByText('Is the total correct?', { exact: true })).toHaveCount(1)
    }

    const listing = await author.request.get(origin + '/api/vaulter/v1/drives/' + opened.driveId + '/nodes')
    expect((await listing.json()).data).toHaveLength(1)
    const comments = await guest.request.get(origin + '/api/vaulter/v1/nodes/' + id + '/comments')
    expect((await comments.json()).data).toHaveLength(2)
    console.log('PROJECT-KEYBOARD-PASS', JSON.stringify({
      route: 'Tab/Enter project → memo → save → comment → shared → reply → back → reopen → reload',
      node: id, before, after, template: opened.memo.template, comment: question.id, reply: reply.id,
      outsider: denied.status(),
    }))
  } finally {
    await author.close()
    await guest.close()
    await outsider.close()
  }
})
