---
"@vaulter/vue": minor
---

Add controlled and uncontrolled multiple selection to VaulterDrive and VaulterNodeList, with keyboard ranges and selection events. Single selection and its existing events remain the default. Drive now forwards the list slots, including the new preview slot.

Import `@vaulter/vue/theme.css` and put `data-vaulter-theme` on a host container to opt in to default theme tokens. Override the `--vaulter-*` custom properties on that container to style each host independently.
