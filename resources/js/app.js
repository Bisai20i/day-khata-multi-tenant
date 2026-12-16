import '../css/app.css';
import '@fontsource-variable/inter';

import { createApp, h } from 'vue';
import { createInertiaApp } from '@inertiajs/vue3';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { installReadOnlyRefusalToast } from '@/lib/readOnlyRefusal';

createInertiaApp({
    resolve: (name) =>
        resolvePageComponent(`./pages/${name}.vue`, import.meta.glob('./pages/**/*.vue')),
    setup({ el, App, props, plugin }) {
        installReadOnlyRefusalToast(props.initialPage.props.errors);

        createApp({ render: () => h(App, props) })
            .use(plugin)
            .mount(el);
    },
});
