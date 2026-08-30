/**
 * Dark mode: ưu tiên User Preference (lưu trong React state/context khi đăng nhập)
 * -> localStorage (persist qua các lần load) -> System Preference (prefers-color-scheme).
 */
export function initTheme() {
  const stored = localStorage.getItem("theme");
  const systemPrefersDark = window.matchMedia("(prefers-color-scheme: dark)").matches;
  const isDark = stored ? stored === "dark" : systemPrefersDark;

  document.documentElement.classList.toggle("dark", isDark);
}

export function toggleTheme(): "light" | "dark" {
  const isDark = document.documentElement.classList.toggle("dark");
  localStorage.setItem("theme", isDark ? "dark" : "light");
  return isDark ? "dark" : "light";
}
