import { useLayoutEffect, useRef, useState, type ComponentType, type FunctionComponent, type RefObject } from 'react';

/*
 * Everything of Bloxent is free, and our name on it is what we ask for it (LICENSE). Around every page of ours: it writes the line with the name
 * where none is seen yet, and where the line is hidden the page says so instead of working. Nothing is sent anywhere, nothing is deleted, and with
 * the line back the page is back by itself. The same file in every extension.
 */
const MARK = '527aaa091a0357eece55f36c5c491343';
const LINK = 'https://zrzur.com';

const WORDS: Record<string, [title: string, text: string]> = {
    en: ['Our name is missing here', 'The extensions of Bloxent are free, and in return the line "Bloxent by Zrzur" stays visible. On this panel it is hidden, so this page does not work. Show the line again and the page comes back by itself. Your servers and files are not touched.'],
    ar: ['اسمنا غير ظاهر هنا', 'إضافات Bloxent مجانية، وفي المقابل يبقى السطر "Bloxent by Zrzur" ظاهرًا. هذا السطر مخفي في هذه اللوحة، لذلك لا تعمل هذه الصفحة. أظهر السطر من جديد وستعود الصفحة وحدها. لم يُمس أي من خوادمك أو ملفاتك.'],
    de: ['Unser Name fehlt hier', 'Die Erweiterungen von Bloxent sind kostenlos, dafür bleibt die Zeile "Bloxent by Zrzur" sichtbar. In diesem Panel ist sie versteckt, deshalb arbeitet diese Seite nicht. Zeige die Zeile wieder, dann kommt die Seite von selbst zurück. Deine Server und Dateien sind unberührt.'],
    fr: ['Notre nom manque ici', "Les extensions de Bloxent sont gratuites ; en échange, la ligne « Bloxent by Zrzur » reste visible. Sur ce panel, elle est masquée, cette page ne fonctionne donc pas. Affichez de nouveau la ligne et la page reviendra d'elle-même. Vos serveurs et vos fichiers ne sont pas touchés."],
    es: ['Aquí falta nuestro nombre', 'Las extensiones de Bloxent son gratuitas y, a cambio, la línea "Bloxent by Zrzur" sigue visible. En este panel está oculta, por eso esta página no funciona. Vuelve a mostrar la línea y la página regresará sola. Tus servidores y archivos no se han tocado.'],
    ru: ['Здесь нет нашего имени', 'Расширения Bloxent бесплатны, а взамен строка «Bloxent by Zrzur» остаётся видимой. В этой панели она скрыта, поэтому страница не работает. Покажите строку снова, и страница вернётся сама. Ваши серверы и файлы не затронуты.'],
    zh: ['这里缺少我们的名字', 'Bloxent 的扩展是免费的，作为回报，“Bloxent by Zrzur”这一行需要保持可见。此面板隐藏了它，因此本页面无法使用。重新显示这一行后，页面会自动恢复。您的服务器和文件没有受到影响。'],
};

/** Drawn, and not put beside the page. A page that a person moved sideways, or that is wider than the window, is not "beside". */
function drawn(one: HTMLElement): boolean {
    const box = one.getBoundingClientRect();
    if (box.width < 8 || box.height < 5) return false;
    if (one.checkVisibility && !one.checkVisibility({ opacityProperty: true, visibilityProperty: true })) return false;
    let moved = 0;
    for (let at = one.parentElement; at; at = at.parentElement) moved += at.scrollLeft;
    const [left, right, far] = [box.left + moved, box.right + moved, Math.max(window.innerWidth, 4000)];
    // Nobody can scroll to what lies before the start of the page; behind its end there may be more of it.
    return getComputedStyle(one.parentElement ?? one).direction === 'rtl' ? left < window.innerWidth && right > -far : right > 0 && left < far;
}

/** Whether a person can see it: drawn, not see-through, not tiny. Below the fold counts as seen. */
function seen(one: HTMLElement): boolean {
    if (!drawn(one)) return false;
    const { fontSize, color } = getComputedStyle(one);
    const alpha = /[,/]\s*([\d.]+)(%?)\)$/.exec(/^rgba|\//.test(color) ? color : '');
    return parseFloat(fontSize) >= 7 && (!alpha || Number(alpha[1]) / (alpha[2] ? 100 : 1) >= 0.15);
}

/** Whether the page around the line is in front of somebody. In the background, on paper or folded away by the panel nothing is judged. */
function shown(line: HTMLElement | null): boolean {
    if (document.hidden || window.innerWidth < 80 || window.matchMedia('print').matches) return false;
    let page = line?.parentElement;
    while (page && getComputedStyle(page).display === 'contents') page = page.parentElement;
    return !page || drawn(page);
}

/** The line of the panel's look, or of whoever else shows it. */
const theirs = () => [...document.querySelectorAll<HTMLElement>(`a[href="${LINK}"]`)].some((one) => !one.closest('[data-byteprint-named]') && seen(one));

function Line({ own }: { own: RefObject<HTMLParagraphElement | null> }) {
    return (
        <p ref={own} dir='ltr' data-byteprint-named={MARK} className='py-6 text-center text-xs text-muted-foreground'>
            Bloxent by{' '}
            <a href={LINK} target='_blank' rel='noopener noreferrer' className='underline-offset-4 hover:text-foreground hover:underline'>
                Zrzur
            </a>{' '}
            &copy; 2026
        </p>
    );
}

function around<P extends object>(Page: ComponentType<P>): FunctionComponent<P> {
    return function Named(props: P) {
        // Where the panel or its look shows such a line already, ours stays away.
        const [other, setOther] = useState(false);
        const [hidden, setHidden] = useState(false);
        const own = useRef<HTMLParagraphElement>(null);
        // A layout effect: React ends it while the page waits for an answer and is not drawn, and starts it anew afterwards.
        useLayoutEffect(() => {
            let missed = 0;
            let next: ReturnType<typeof setTimeout>;
            const look = () => {
                const line = own.current;
                const there = theirs();
                // Our own line is known by its place, not by its address: a translated page or a proxy may write that anew.
                const mine = line?.querySelector('a');
                const judged = shown(line);
                setOther(there);
                // Three times in a row: a page that is just being drawn is no hidden name.
                if (there || (mine && seen(mine))) missed = 0;
                else if (judged) missed++;
                if (judged) setHidden(missed >= 3);
                next = setTimeout(look, missed ? 1500 : 10_000);
            };
            look();
            return () => clearTimeout(next);
        }, []);
        const language = document.documentElement.lang.slice(0, 2);
        const [title, text] = WORDS[language] ?? WORDS.en!;

        return (
            <>
                {hidden ? (
                    <div dir={language === 'ar' ? 'rtl' : 'ltr'} role='alert' style={{ maxWidth: '44rem', margin: '0 auto', padding: '4rem 1.5rem 1rem', textAlign: 'start' }}>
                        <h1 style={{ fontSize: '1.25rem', fontWeight: 600 }}>{title}</h1>
                        <p className='text-muted-foreground' style={{ marginTop: '.75rem', lineHeight: 1.7 }}>{text}</p>
                    </div>
                ) : (
                    <Page {...props} />
                )}
                {(!other || hidden) && <Line own={own} />}
            </>
        );
    };
}

/** screens.register('main', named(() => import('./Page'))) */
export function named<P extends object>(load: () => Promise<{ default: ComponentType<P> }>): () => Promise<{ default: FunctionComponent<P> }> {
    let page: FunctionComponent<P> | undefined;
    return () => load().then((one) => ({ default: (page ??= around(one.default)) }));
}
