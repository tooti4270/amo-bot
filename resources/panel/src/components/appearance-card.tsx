import { Check } from 'lucide-react'
import { Card, CardContent, CardDescription, CardHeader, CardHeading, CardTitle } from '@/components/ui/card'
import { THEMES, useTheme } from '@/lib/theme'
import { cn } from '@/lib/utils'

/** What the «ظاهر» section is, under the page's title in either panel: kept in the browser, not with the shop. */
export const APPEARANCE_DESCRIPTION = 'ظاهر پنل؛ در همین مرورگر ذخیره می‌شود، نه در فروشگاه.'

/**
 * The «ظاهر» settings section of both panels: nine colour themes, five dark and four light, each a tidy swatch card
 * in a fixed grid — applied at once and kept in this browser (lib/theme).
 */
export function AppearanceCard() {
  const { theme, choose } = useTheme()

  return (
    <Card>
      <CardHeader className="pb-4">
        <CardHeading>
          <CardTitle className="text-heading">تم رنگی</CardTitle>
          <CardDescription>رنگ‌بندی پنل؛ همان لحظه اعمال می‌شود و هر مرورگر انتخاب خودش را نگه می‌دارد.</CardDescription>
        </CardHeading>
      </CardHeader>
      <CardContent className="pb-5">
        <div className="grid grid-cols-3 gap-2 sm:grid-cols-5" role="radiogroup" aria-label="تم پنل">
          {THEMES.map((t) => (
            <button
              key={t.value}
              type="button"
              role="radio"
              aria-checked={theme === t.value}
              onClick={() => choose(t.value)}
              className={cn(
                'group overflow-hidden rounded-xl border text-start transition-shadow',
                theme === t.value ? 'border-selected shadow-[0_0_0_2px_var(--focus)]' : 'border-border hover:border-border-strong',
              )}
            >
              <span className="relative block h-12" style={{ background: t.swatch }}>
                {theme === t.value && (
                  <span className="absolute end-1.5 top-1.5 grid size-5 place-items-center rounded-full bg-black/35 text-white">
                    <Check className="size-3.5" aria-hidden />
                  </span>
                )}
              </span>
              <span className="block bg-card px-2.5 py-1.5 text-footnote font-medium">{t.label}</span>
            </button>
          ))}
        </div>
      </CardContent>
    </Card>
  )
}
