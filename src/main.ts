// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
import { createApp } from 'vue'
import App from './App.vue'

// The library's stylesheet: the admin shell, its underline tab strip and the board cards are
// styled by it, and this Vite entry is the only thing the admin page loads.
import '@conduction/nextcloud-vue/dist/nextcloud-vue.css'

const app = createApp(App)
app.mount('#versioniq')
