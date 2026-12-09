import backendManualRaw from '@manuals/后台使用说明.md?raw'
import frontendManualRaw from '@manuals/前台使用说明.md?raw'

import { extractFaqs, extractImpactMappings, parseManual } from '../utils/manual-parser'

const assetBaseUrl = import.meta.env.BASE_URL

export const backendManual = parseManual(backendManualRaw, 'backend', assetBaseUrl)
export const frontendManual = parseManual(frontendManualRaw, 'frontend', assetBaseUrl)

export const allFaqs = [...extractFaqs(backendManual), ...extractFaqs(frontendManual)]

const impactMappingResult = extractImpactMappings(backendManualRaw)
export const impactMappings = impactMappingResult.rows
export const adminManagedNoteHtml = impactMappingResult.adminManagedNoteHtml

const updatedDates = [backendManual.meta.updatedAt, frontendManual.meta.updatedAt]
    .filter(Boolean)
    .sort()

export const latestUpdatedAt = updatedDates.length ? updatedDates[updatedDates.length - 1] : ''
