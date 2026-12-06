// src/files-actions.js
import { registerAddToGitCloudAction } from './fileActions/addToGitCloud.js'
import { registerDownloadWithHistoryAction } from './fileActions/downloadWithHistory.js'
import { registerHistorySidebarTab } from './sidebar/historyTab.js'

registerAddToGitCloudAction()
registerDownloadWithHistoryAction()
registerHistorySidebarTab()
