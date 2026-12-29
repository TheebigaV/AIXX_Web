/** The ?redirect= path if it stays on this site, else the fallback. Rejects full URLs, "//host" and "/\host". */
export function safeRedirect(value: string | null, fallback: string): string {
  return value && /^\/(?![/\\])/.test(value) ? value : fallback;
}
