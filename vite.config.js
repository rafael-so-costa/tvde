import {defineConfig} from "vite";
import laravel from "laravel-vite-plugin";
import {bunny} from "laravel-vite-plugin/fonts";
import tailwindcss from "@tailwindcss/vite";
import react from "@vitejs/plugin-react";

export default defineConfig({
    base:"./",
    plugins:[
        laravel({
            input:[
                "resources/css/app.css",
                "resources/js/main.tsx",
                "resources/js/public-ads-marketplace.ts",
                "resources/js/public-analytics.ts",
                "resources/js/public-register.ts",
            ],
            refresh:true,
            fonts:[
                bunny("Instrument Sans",{
                    weights:[400,500,600,700],
                }),
            ],
        }),
        react(),
        tailwindcss(),
    ],
    server:{
        watch:{
            ignored:["**/storage/framework/views/**"],
        },
    },
});
