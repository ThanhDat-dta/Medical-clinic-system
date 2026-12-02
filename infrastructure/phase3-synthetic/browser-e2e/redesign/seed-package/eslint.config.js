export default [{
  files: ["**/*.js"],
  languageOptions: {
    ecmaVersion: 2022,
    sourceType: "module",
    globals: { Buffer: "readonly", console: "readonly", process: "readonly" },
  },
  rules: {
    "no-constant-condition": "error",
    "no-undef": "error",
    "no-unused-vars": "error",
  },
}];
