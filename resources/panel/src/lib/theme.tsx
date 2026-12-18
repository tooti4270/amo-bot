import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react'
import { Moon, Sun, type LucideIcon } from 'lucide-react'
import { readStored, STORAGE_KEYS, writeStored } from '@/lib/storage'

/**
 * The nine colour themes (MirzaBot-style vibrancy, AmoBot order): five dark, four light. The palette itself lives in
 * index.css under [data-theme]; here is only the name, its Persian label, whether it is dark, and its swatch.
 */
export const THEMES = [
  { value: 'navy', label: 'سرمه‌ای', dark: true, swatch: 'linear-gradient(135deg,#0a1120,#155e75 55%,#2dd4bf)' },
  { value: 'purple', label: 'بنفش', dark: true, swatch: 'linear-gradient(135deg,#160b2e,#6d28d9 55%,#e879f9)' },
  { value: 'emerald', label: 'زمردی', dark: true, swatch: 'linear-gradient(135deg,#04150e,#047857 55%,#34d399)' },
  { value: 'sunset', label: 'غروب', dark: true, swatch: 'linear-gradient(135deg,#1c0a12,#be185d 50%,#fb923c)' },
  { value: 'slate', label: 'اسلیت', dark: true, swatch: 'linear-gradient(135deg,#0f172a,#334155 55%,#38bdf8)' },
  { value: 'light', label: 'روشن', dark: false, swatch: 'linear-gradient(135deg,#ffffff,#dbeafe 55%,#2563eb)' },
  { value: 'linen', label: 'کتانی', dark: false, swatch: 'linear-gradient(135deg,#faf6ef,#fde68a 55%,#d97706)' },
  { value: 'mint', label: 'نعنایی', dark: false, swatch: 'linear-gradient(135deg,#f0fdf9,#99f6e4 55%,#0d9488)' },
  { value: 'lavender', label: 'یاسی', dark: false, swatch: 'linear-gradient(135deg,#faf5ff,#ddd6fe 55%,#7c3aed)' },
] as const

export type Theme = (typeof THEMES)[number]['value']

export const isDarkTheme = (theme: Theme): boolean => THEMES.find((t) => t.value === theme)?.dark ?? true

/** A stored choice, with the pre-palette values mapped: 'dark' was the plain dark panel, now navy. */
function storedTheme(): Theme {
  const stored = readStored(STORAGE_KEYS.theme)
  if (stored === 'dark' || stored === null) return 'navy'
  return THEMES.some((t) => t.value === stored) ? (stored as Theme) : 'navy'
}

interface ThemeState {
  theme: Theme
  /** This browser's theme from now on, kept for the next visit. */
  choose: (theme: Theme) => void
  toggle: () => void
}

const ThemeContext = createContext<ThemeState | null>(null)

/**
 * Apply a theme: the `dark` class and `data-theme` palette index.css's tokens hang on, the browser's own controls
 * (color-scheme), and the phone's browser chrome (theme-color, the page background). Each index.html's inline script
 * does the same before first paint.
 */
function apply(theme: Theme) {
  const root = document.documentElement
  const dark = isDarkTheme(theme)
  root.classList.toggle('dark', dark)
  root.dataset.theme = theme
  root.style.colorScheme = dark ? 'dark' : 'light'
  document.querySelector<HTMLMetaElement>('meta[name="theme-color"]')?.setAttribute('content', getComputedStyle(root).getPropertyValue('--surface-1').trim())
}

/** Navy unless this browser chose another palette. There is deliberately no "follow the system" theme. */
export function ThemeProvider({ children }: { children: ReactNode }) {
  const [theme, setTheme] = useState<Theme>(storedTheme)

  useEffect(() => apply(theme), [theme])

  const choose = useCallback((next: Theme) => {
    setTheme(next)
    writeStored(STORAGE_KEYS.theme, next)
  }, [])

  const toggle = useCallback(() => choose(isDarkTheme(theme) ? 'light' : 'navy'), [choose, theme])

  const value = useMemo(() => ({ theme, choose, toggle }), [theme, choose, toggle])

  return <ThemeContext.Provider value={value}>{children}</ThemeContext.Provider>
}

export function useTheme(): ThemeState {
  const context = useContext(ThemeContext)
  if (!context) throw new Error('useTheme must be used inside <ThemeProvider>')
  return context
}

/** The one-tap switch to the other side, as every screen's header offers it: what it does and its icon. */
export function useThemeSwitch(): { toggle: () => void; label: string; icon: LucideIcon } {
  const { theme, toggle } = useTheme()

  return isDarkTheme(theme) ? { toggle, label: 'تم روشن', icon: Sun } : { toggle, label: 'تم تاریک', icon: Moon }
}
