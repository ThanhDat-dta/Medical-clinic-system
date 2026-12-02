export default [{
  files: ["**/*.js"],
  languageOptions: {
    ecmaVersion: 2022,
    sourceType: "module",
    globals: {
      console: "readonly",
      fetch: "readonly",
      localStorage: "readonly",
      process: "readonly",
      URL: "readonly",
    },
  },
  rules: {
    "no-constant-condition": "error",
    "no-undef": "error",
    "no-unused-vars": "error",
  },
}];
