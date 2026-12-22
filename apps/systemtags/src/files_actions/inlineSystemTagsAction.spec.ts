/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFolder, IView } from '@nextcloud/files'

import { emit, subscribe } from '@nextcloud/event-bus'
import { File, Permission } from '@nextcloud/files'
import { beforeEach, describe, expect, test, vi } from 'vitest'
import * as serviceTagApi from '../services/api.ts'
import { setNodeSystemTags } from '../utils.ts'
import { action } from './inlineSystemTagsAction.ts'

const view = {
	id: 'files',
	name: 'Files',
} as IView

describe('Inline system tags action conditions tests', () => {
	test('Default values', () => {
		const file = new File({
			id: 1,
			source: 'https://cloud.domain.com/remote.php/dav/files/admin/foobar.txt',
			owner: 'admin',
			mime: 'text/plain',
			permissions: Permission.ALL,
			root: '/files/admin',
		})

		expect(action.id).toBe('system-tags')
		expect(action.displayName({
			nodes: [file],
			view,
			folder: {} as IFolder,
			contents: [],
		})).toBe('')
		expect(action.iconSvgInline({
			nodes: [file],
			view,
			folder: {} as IFolder,
			contents: [],
		})).toBe('')
		expect(action.default).toBeUndefined()
		expect(action.enabled).toBeDefined()
		expect(action.order).toBe(0)
		// Always enabled
		expect(action.enabled!({
			nodes: [file],
			view,
			folder: {} as IFolder,
			contents: [],
		})).toBe(true)
	})

	test('Enabled with valid system tags', () => {
		const file = new File({
			id: 1,
			source: 'https://cloud.domain.com/remote.php/dav/files/admin/foobar.txt',
			owner: 'admin',
			mime: 'text/plain',
			permissions: Permission.ALL,
			attributes: {
				'system-tags': {
					'system-tag': 'Confidential',
				},
			},
			root: '/files/admin',
		})

		expect(action.enabled!({
			nodes: [file],
			view,
			folder: {} as IFolder,
			contents: [],
		})).toBe(true)
	})
})

describe('Inline system tags action render tests', () => {
	beforeEach(() => {
		vi.spyOn(serviceTagApi, 'fetchTags').mockImplementation(async () => {
			return []
		})
	})

	test('Render something even when Node does not have system tags', async () => {
		const file = new File({
			id: 1,
			source: 'http://localhost/remote.php/dav/files/admin/foobar.txt',
			owner: 'admin',
			mime: 'text/plain',
			permissions: Permission.ALL,
			root: '/files/admin',
		})

		const result = await action.renderInline!({
			nodes: [file],
			view,
			folder: {} as IFolder,
			contents: [],
		})
		expect(result).toBeInstanceOf(HTMLElement)
		expect(result!.outerHTML).toMatchInlineSnapshot('"<div data-systemtags-fileid="1"></div>"')
	})

	test('Render a single system tag', async () => {
		const file = new File({
			id: 1,
			source: 'http://localhost/remote.php/dav/files/admin/foobar.txt',
			owner: 'admin',
			mime: 'text/plain',
			permissions: Permission.ALL,
			attributes: {
				'system-tags': {
					'system-tag': 'Confidential',
				},
			},
			root: '/files/admin',
		})

		const result = await action.renderInline!({
			nodes: [file],
			view,
			folder: {} as IFolder,
			contents: [],
		})
		expect(result).toBeInstanceOf(HTMLElement)
		expect(result!.outerHTML).toMatchInlineSnapshot('"<div data-systemtags-fileid="1"><ul class="files-list__system-tags" aria-label="Assigned collaborative tags"><li class="files-list__system-tag" data-systemtag-name="Confidential">Confidential</li></ul></div>"')
	})

	test('Render two system tags', async () => {
		const file = new File({
			id: 1,
			source: 'http://localhost/remote.php/dav/files/admin/foobar.txt',
			owner: 'admin',
			mime: 'text/plain',
			permissions: Permission.ALL,
			attributes: {
				'system-tags': {
					'system-tag': ['Important', 'Confidential'],
				},
			},
			root: '/files/admin',
		})

		const result = await action.renderInline!({
			nodes: [file],
			view,
			folder: {} as IFolder,
			contents: [],
		})
		expect(result).toBeInstanceOf(HTMLElement)
		expect(result!.outerHTML).toMatchInlineSnapshot('"<div data-systemtags-fileid="1"><ul class="files-list__system-tags" aria-label="Assigned collaborative tags"><li class="files-list__system-tag" data-systemtag-name="Important">Important</li><li class="files-list__system-tag" data-systemtag-name="Confidential">Confidential</li></ul></div>"')
	})

	test('Render multiple system tags', async () => {
		const file = new File({
			id: 1,
			source: 'http://localhost/remote.php/dav/files/admin/foobar.txt',
			owner: 'admin',
			mime: 'text/plain',
			permissions: Permission.ALL,
			attributes: {
				'system-tags': {
					'system-tag': [
						'Important',
						'Confidential',
						'Secret',
						'Classified',
					],
				},
			},
			root: '/files/admin',
		})

		const result = await action.renderInline!({
			nodes: [file],
			view,
			folder: {} as IFolder,
			contents: [],
		})
		expect(result).toBeInstanceOf(HTMLElement)
		expect(result!.outerHTML).toMatchInlineSnapshot('"<div data-systemtags-fileid="1"><ul class="files-list__system-tags" aria-label="Assigned collaborative tags"><li class="files-list__system-tag" data-systemtag-name="Important">Important</li><li class="files-list__system-tag files-list__system-tag--more" data-systemtag-name="+3" title="Confidential, Secret, Classified" aria-hidden="true" role="presentation">+3</li><li class="files-list__system-tag hidden-visually" data-systemtag-name="Confidential">Confidential</li><li class="files-list__system-tag hidden-visually" data-systemtag-name="Secret">Secret</li><li class="files-list__system-tag hidden-visually" data-systemtag-name="Classified">Classified</li></ul></div>"')
	})

	test('Render gets updated on system tag change', async () => {
		const file = new File({
			id: 1,
			source: 'http://localhost/remote.php/dav/files/admin/foobar.txt',
			owner: 'admin',
			mime: 'text/plain',
			permissions: Permission.ALL,
			attributes: {
				'system-tags': {
					'system-tag': [
						'Important',
						'Confidential',
						'Secret',
						'Classified',
					],
				},
			},
			root: '/files/admin',
		})

		const result = await action.renderInline!({
			nodes: [file],
			view,
			folder: {} as IFolder,
			contents: [],
		}) as HTMLElement
		document.body.appendChild(result)
		expect(result).toBeInstanceOf(HTMLElement)
		expect(document.body.innerHTML).toMatchInlineSnapshot('"<div data-systemtags-fileid="1"><ul class="files-list__system-tags" aria-label="Assigned collaborative tags"><li class="files-list__system-tag" data-systemtag-name="Important">Important</li><li class="files-list__system-tag files-list__system-tag--more" data-systemtag-name="+3" title="Confidential, Secret, Classified" aria-hidden="true" role="presentation">+3</li><li class="files-list__system-tag hidden-visually" data-systemtag-name="Confidential">Confidential</li><li class="files-list__system-tag hidden-visually" data-systemtag-name="Secret">Secret</li><li class="files-list__system-tag hidden-visually" data-systemtag-name="Classified">Classified</li></ul></div>"')

		// Subscribe to the event
		const eventPromise = new Promise((resolve) => {
			subscribe('systemtags:node:updated', () => {
				setTimeout(resolve, 100)
			})
		})

		// Change tags
		setNodeSystemTags(file, ['Public'])
		emit('systemtags:node:updated', file)
		expect(file.attributes!['system-tags']!['system-tag']).toEqual(['Public'])

		// Wait for the event to be processed
		await eventPromise

		expect(document.body.innerHTML).toMatchInlineSnapshot('"<div data-systemtags-fileid="1"><ul class="files-list__system-tags" aria-label="Assigned collaborative tags"><li class="files-list__system-tag" data-systemtag-name="Public">Public</li></ul></div>"')
	})
})

describe('Inline system tags action colors', () => {
	const tag = {
		id: '1',
		displayName: 'Confidential',
		color: '000000',
		etag: '123',
		userVisible: true,
		userAssignable: true,
		canAssign: true,
	}

	beforeEach(() => {
		document.body.innerHTML = ''
		vi.spyOn(serviceTagApi, 'fetchTags').mockImplementation(async () => {
			return [tag]
		})
	})

	test('Render a single system tag', async () => {
		const file = new File({
			id: 1,
			source: 'http://localhost/remote.php/dav/files/admin/foobar.txt',
			owner: 'admin',
			mime: 'text/plain',
			permissions: Permission.ALL,
			attributes: {
				'system-tags': {
					'system-tag': 'Confidential',
				},
			},
			root: '/files/admin',
		})

		const result = await action.renderInline!({
			nodes: [file],
			view,
			folder: {} as IFolder,
			contents: [],
		})
		expect(result).toBeInstanceOf(HTMLElement)
		expect(result!.outerHTML).toMatchInlineSnapshot('"<div data-systemtags-fileid="1"><ul class="files-list__system-tags" aria-label="Assigned collaborative tags"><li class="files-list__system-tag" data-systemtag-name="Confidential" style="--systemtag-color: #000000;" data-systemtag-color="true">Confidential</li></ul></div>"')
	})

	test('Render a single system tag with invalid WCAG color', async () => {
		const file = new File({
			id: 1,
			source: 'http://localhost/remote.php/dav/files/admin/foobar.txt',
			owner: 'admin',
			mime: 'text/plain',
			permissions: Permission.ALL,
			attributes: {
				'system-tags': {
					'system-tag': 'Confidential',
				},
			},
			root: '/files/admin',
		})

		document.body.setAttribute('data-themes', 'theme-dark')

		const result = await action.renderInline!({
			nodes: [file],
			view,
			folder: {} as IFolder,
			contents: [],
		})
		expect(result).toBeInstanceOf(HTMLElement)
		expect(result!.outerHTML).toMatchInlineSnapshot('"<div data-systemtags-fileid="1"><ul class="files-list__system-tags" aria-label="Assigned collaborative tags"><li class="files-list__system-tag" data-systemtag-name="Confidential" style="--systemtag-color: #646464;" data-systemtag-color="true">Confidential</li></ul></div>"')

		document.body.removeAttribute('data-themes')
	})

	test('Rendered color gets updated on system tag change', async () => {
		const file = new File({
			id: 1,
			source: 'http://localhost/remote.php/dav/files/admin/foobar.txt',
			owner: 'admin',
			mime: 'text/plain',
			permissions: Permission.ALL,
			attributes: {
				'system-tags': {
					'system-tag': 'Confidential',
				},
			},
			root: '/files/admin',
		})

		const result = await action.renderInline!({
			nodes: [file],
			view,
			folder: {} as IFolder,
			contents: [],
		}) as HTMLElement
		document.body.appendChild(result)
		expect(result).toBeInstanceOf(HTMLElement)
		expect(document.body.innerHTML).toMatchInlineSnapshot('"<div data-systemtags-fileid="1"><ul class="files-list__system-tags" aria-label="Assigned collaborative tags"><li class="files-list__system-tag" data-systemtag-name="Confidential" style="--systemtag-color: #000000;" data-systemtag-color="true">Confidential</li></ul></div>"')

		// Subscribe to the event
		const eventPromise = new Promise((resolve) => {
			subscribe('systemtags:tag:updated', () => {
				setTimeout(resolve, 100)
			})
		})

		// Change tag color
		tag.color = '456789'
		emit('systemtags:tag:updated', tag)

		// Wait for the event to be processed
		await eventPromise

		expect(document.body.innerHTML).toMatchInlineSnapshot('"<div data-systemtags-fileid="1"><ul class="files-list__system-tags" aria-label="Assigned collaborative tags"><li class="files-list__system-tag" data-systemtag-name="Confidential" style="--systemtag-color: #456789;" data-systemtag-color="true">Confidential</li></ul></div>"')
	})
})

describe('Inline system tags action with tags created in the tag picker', () => {
	const confidential = {
		id: '1',
		displayName: 'Confidential',
		color: '000000',
		etag: '123',
		userVisible: true,
		userAssignable: true,
		canAssign: true,
	}

	const fileWithTags = (id: number, tags: string[]) => new File({
		id,
		source: `http://localhost/remote.php/dav/files/admin/file-${id}.txt`,
		owner: 'admin',
		mime: 'text/plain',
		permissions: Permission.ALL,
		attributes: {
			'system-tags': {
				'system-tag': tags,
			},
		},
		root: '/files/admin',
	})

	const render = async (file: File) => {
		const result = await action.renderInline!({
			nodes: [file],
			view,
			folder: {} as IFolder,
			contents: [],
		})
		return result as HTMLElement
	}

	const createTag = (displayName: string) => {
		// The picker creates tags without an id or color
		emit('systemtags:tag:created', { displayName, userVisible: true, userAssignable: true, canAssign: true } as never)
	}

	const waitFor = (event: 'systemtags:tag:updated' | 'systemtags:node:updated') => new Promise((resolve) => {
		subscribe(event, () => setTimeout(resolve, 100))
	})

	beforeEach(() => {
		document.body.innerHTML = ''
	})

	test('Existing tag keeps its color when a tag was created before the cache was loaded', async () => {
		const fetchTags = vi.spyOn(serviceTagApi, 'fetchTags').mockResolvedValue([{ ...confidential, displayName: 'Existing' }])
		createTag('Created')

		const result = await render(fileWithTags(11, ['Existing']))
		expect(fetchTags).toHaveBeenCalled()
		expect(result.querySelector('[data-systemtag-name="Existing"]')!.getAttribute('data-systemtag-color')).toBe('true')
	})

	test('Color change is applied to a tag that was just created', async () => {
		vi.spyOn(serviceTagApi, 'fetchTags').mockResolvedValue([confidential])
		createTag('Fresh')

		const file = fileWithTags(12, ['Fresh'])
		const result = await render(file)
		document.body.appendChild(result)
		expect(result.querySelector('[data-systemtag-name="Fresh"]')!.hasAttribute('data-systemtag-color')).toBe(false)

		const updated = waitFor('systemtags:node:updated')
		emit('systemtags:node:updated', file)
		await updated

		const eventPromise = waitFor('systemtags:tag:updated')
		emit('systemtags:tag:updated', { ...confidential, id: '2', displayName: 'Fresh', color: 'b6469d' })
		await eventPromise

		const tagElement = document.querySelector('[data-systemtag-name="Fresh"]') as HTMLElement
		expect(tagElement.getAttribute('data-systemtag-color')).toBe('true')
		expect(tagElement.style.getPropertyValue('--systemtag-color')).toBe('#b6469d')
	})

	test('Removing the color removes the colored style', async () => {
		vi.spyOn(serviceTagApi, 'fetchTags').mockResolvedValue([confidential])
		const result = await render(fileWithTags(13, ['Confidential']))
		document.body.appendChild(result)

		const eventPromise = waitFor('systemtags:tag:updated')
		emit('systemtags:tag:updated', { ...confidential, color: '' })
		await eventPromise

		const tagElement = document.querySelector('[data-systemtag-name="Confidential"]') as HTMLElement
		expect(tagElement.hasAttribute('data-systemtag-color')).toBe(false)
		expect(tagElement.style.getPropertyValue('--systemtag-color')).toBe('')
	})
})
