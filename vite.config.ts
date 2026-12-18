import {defineConfig} from 'vite'
import react from '@vitejs/plugin-react'

export default defineConfig({
 plugins:[react()],
 publicDir:false,
 base:'/nexo-ui/',
 build:{outDir:'backend-laravel/public/nexo-ui',emptyOutDir:true,chunkSizeWarningLimit:1800}
})
