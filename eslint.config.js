import js from "@eslint/js";
import parser from "@typescript-eslint/parser";
import globals from "globals";

export default [
  {
    ignores: ["**/*.min.js"]
  },
  js.configs.recommended,
  {
    files: ["src/scripts/job-panel.ts"],
    languageOptions: {
      parser,
      globals: globals.browser
    },
    rules: {
      "no-unused-vars": "off",
      "no-undef": "off"
    }
  },
  {
    files: ["src/scripts/**/*.js"],
    languageOptions: {
      ecmaVersion: 2020,
      sourceType: "script",
      globals: {
        ...globals.browser,
        ...globals.jquery,
        ConfirmSubmit: "readonly",
        fitvids: "readonly",
        Mark: "readonly",
        wp: "readonly",
        ajaxurl: "readonly",
        jQuery: "readonly",
        $: "readonly"
      }
    },
    rules: {
      "no-var": "off",
      "prefer-const": "warn",
      "no-unused-vars": ["warn", { "args": "none" }]
    }
  }
];
