import {defineConfig} from '@playwright/test'
const port=Number(process.env.NEXO_SMOKE_PORT||4196)
if(!Number.isInteger(port)||port<1024||port>65535)throw Error('NEXO_SMOKE_PORT inválida')
const baseURL='http://127.0.0.1:'+port
export default defineConfig({
 testDir:'./smoke',workers:1,retries:0,
 use:{baseURL,browserName:'chromium',headless:true,serviceWorkers:'block'},
 webServer:{command:'npx vite preview --host 127.0.0.1 --strictPort --port '+port,url:baseURL+'/nexo-ui/',reuseExistingServer:false}
})
