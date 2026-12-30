import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
    darkMode: 'class',

    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
    ],

    theme: {
        extend: {
            colors: {
                primary: '#2563EB',
                'primary-light': '#DBEAFE',
                surface: '#F8FAFC',
                border: '#E2E8F0',
                success: '#16A34A',
                warning: '#F59E0B',
                danger: '#DC2626',
                'text-primary': '#0F172A',
                'text-secondary': '#475569',
            },
            fontFamily: {
                sans: ['Inter', ...defaultTheme.fontFamily.sans],
            },
        },
    },

    // Só aplica o estilo de formulário em quem pede a classe (form-input etc.).
    plugins: [forms({ strategy: 'class' })],
};
