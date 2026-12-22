import { Camera, ChevronLeft, ChevronRight, Download, FileSpreadsheet, FileText, Image, Paperclip, Upload } from '@lucide/vue'

export default defineNuxtPlugin(() => {
  registerIcons({
    camera: Camera,
    'chevron-left': ChevronLeft,
    'chevron-right': ChevronRight,
    download: Download,
    'file-spreadsheet': FileSpreadsheet,
    'file-text': FileText,
    image: Image,
    paperclip: Paperclip,
    upload: Upload,
  })
  registerStateReset(releaseAll)
})
