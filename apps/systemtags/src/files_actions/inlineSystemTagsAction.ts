/*!
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { IFileAction, INode } from '@nextcloud/files'
import type { ServerTag, Tag, TagWithId } from '../types.ts'

import { subscribe } from '@nextcloud/event-bus'
import { t } from '@nextcloud/l10n'
import logger from '../logger.ts'
import { fetchTags } from '../services/api.ts'
import { getNodeSystemTags } from '../utils.ts'
import { elementColor, isDarkModeEnabled } from '../utils/colorUtils.ts'

import '../css/fileEntryInlineSystemTags.scss'

// Init tag cache
const cache: TagWithId[] = []

export const action: IFileAction = {
	id: 'system-tags',
	displayName: () => '',
	iconSvgInline: () => '',

	enabled({ nodes }) {
		// Only show the action on single nodes
		if (nodes.length !== 1) {
			return false
		}

		// Always show the action, even if there are no tags
		// This will render an empty tag list and allow events to update it
		return true
	},

	async exec() {
		return null
	},

	async renderInline({ nodes }) {
		if (nodes.length !== 1 || !nodes[0]) {
			return null
		}
		return await renderInline(nodes[0])
	},

	order: 0,
}

// Subscribe to the events
subscribe('systemtags:node:updated', updateSystemTagsHtml)
subscribe('systemtags:tag:created', addTag)
subscribe('systemtags:tag:deleted', removeTag)
subscribe('systemtags:tag:updated', updateTag)

/**
 * Update the system tags html when the node is updated
 *
 * @param node - The updated node
 */
async function updateSystemTagsHtml(node: INode) {
	const systemTagsHtml = await renderInline(node)
	const elements = document.querySelectorAll(`[data-systemtags-fileid="${node.id}"]`)
	for (const element of elements) {
		element.replaceWith(systemTagsHtml)
	}
}

/**
 * Add and remove tags from the cache
 *
 * @param tag - The tag to add
 */
function addTag(tag: Tag | ServerTag) {
	const displayName = 'displayName' in tag ? tag.displayName : tag.name
	if (cache.some((t) => t.displayName === displayName)) {
		return
	}
	cache.push({ ...tag, displayName } as TagWithId)
}

/**
 * Remove a tag from the cache
 *
 * @param tag - The tag to remove
 */
function removeTag(tag: TagWithId) {
	cache.splice(cache.findIndex((t) => t.id === tag.id), 1)
}

/**
 * Update a tag in the cache
 *
 * @param tag - The tag to update
 */
function updateTag(tag: TagWithId) {
	const index = cache.findIndex((t) => t.id === tag.id || t.displayName === tag.displayName)
	if (index !== -1) {
		cache[index] = tag
	}
	updateSystemTagsColorAttribute(tag)
}

/**
 * Update the color attribute of the system tags
 *
 * @param tag - The tag to update
 */
function updateSystemTagsColorAttribute(tag: TagWithId) {
	document.querySelectorAll(`[data-systemtag-name="${CSS.escape(tag.displayName)}"]`).forEach((element) => {
		if (tag.color) {
			(element as HTMLElement).style.setProperty('--systemtag-color', getTagColor(tag.color))
			element.setAttribute('data-systemtag-color', 'true')
		} else {
			(element as HTMLElement).style.removeProperty('--systemtag-color')
			element.removeAttribute('data-systemtag-color')
		}
	})
}

/**
 * Adjust a tag color for contrast against the current background
 *
 * @param color - The tag color without leading '#'
 */
function getTagColor(color: string): string {
	// Make sure contrast is good and follow WCAG guidelines
	const mainBackgroundColor = getComputedStyle(document.body)
		.getPropertyValue('--color-main-background')
		.replace('#', '') || (isDarkModeEnabled() ? '000000' : 'ffffff')
	return elementColor(`#${color}`, `#${mainBackgroundColor}`)
}

/**
 * Render a single tag element
 *
 * @param tag - The tag to render
 * @param isMore - Whether this is a "more" tag
 */
function renderTag(tag: string, isMore = false): HTMLElement {
	const tagElement = document.createElement('li')
	tagElement.classList.add('files-list__system-tag')
	tagElement.setAttribute('data-systemtag-name', tag)
	tagElement.textContent = tag

	// Set the color if it exists
	const cachedTag = cache.find((t) => t.displayName === tag)
	if (cachedTag?.color) {
		tagElement.style.setProperty('--systemtag-color', getTagColor(cachedTag.color))
		tagElement.setAttribute('data-systemtag-color', 'true')
	}

	if (isMore) {
		tagElement.classList.add('files-list__system-tag--more')
	}

	return tagElement
}

/**
 * Render the inline system tags for a node
 *
 * @param node - The node to render the tags for
 */
async function renderInline(node: INode): Promise<HTMLElement> {
	// Ensure we have the system tags as an array
	const tags = getNodeSystemTags(node)
	const systemTagsElementWrapper = document.createElement('div')
	systemTagsElementWrapper.setAttribute('data-systemtags-fileid', node.id || '')

	if (tags.length > 0) {
		const systemTagsElement = document.createElement('ul')
		systemTagsElement.classList.add('files-list__system-tags')
		systemTagsElement.setAttribute('aria-label', t('files', 'Assigned collaborative tags'))
		systemTagsElementWrapper.appendChild(systemTagsElement)

		// Fetch the tags if any of the node tags is not cached yet
		if (tags.some((tag) => !cache.some((t) => t.displayName === tag))) {
			try {
				// Best would be to support attributes from webdav,
				// but currently the library does not support it
				for (const tag of await fetchTags()) {
					const index = cache.findIndex((t) => t.displayName === tag.displayName)
					if (index === -1) {
						cache.push(tag)
					} else {
						cache[index] = tag
					}
				}
			} catch (error) {
				logger.error('Failed to fetch tags', { error })
			}
		}

		systemTagsElement.append(renderTag(tags[0]!))
		if (tags.length === 2) {
			// Special case only two tags:
			// the overflow fake tag would take the same space as this, so render it
			systemTagsElement.append(renderTag(tags[1]!))
		} else if (tags.length > 1) {
			// More tags than the one we're showing
			// So we add a overflow element indicating there are more tags
			const moreTagElement = renderTag('+' + (tags.length - 1), true)
			moreTagElement.setAttribute('title', tags.slice(1).join(', '))
			// because the title is not accessible we hide this element for screen readers (see alternative below)
			moreTagElement.setAttribute('aria-hidden', 'true')
			moreTagElement.setAttribute('role', 'presentation')
			systemTagsElement.append(moreTagElement)

			// For accessibility the tags are listed, as the title is not accessible
			// but those tags are visually hidden
			for (const tag of tags.slice(1)) {
				const tagElement = renderTag(tag)
				tagElement.classList.add('hidden-visually')
				systemTagsElement.append(tagElement)
			}
		}
	}

	return systemTagsElementWrapper
}
