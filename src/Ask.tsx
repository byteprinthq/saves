import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Button, Dialog, httpErrorToHuman, Input, Select, Spinner, Switch } from '@pterodactyl/sdk';
import { api, send, stopOf, type Job, type Kept, type Own, type PageData, type Plan, type Rule, type Save } from './api';
import { apart, bytes, count, useWords } from './words';

export type Question =
    | { what: 'create' | 'import' | 'game' }
    | { what: 'switch' | 'rename' | 'copy' | 'pack' | 'delete' | 'wipe'; save: Save }
    | { what: 'back' | 'forget'; kept: Kept }
    | { what: 'plan'; plan?: Plan }
    | { what: 'unplan'; plan: Plan };

interface Props {
    question: Question;
    server: string;
    data: PageData;
    nameOf: (save: Save) => string;
    onClose: () => void;
    onDone: (job?: Job) => void;
}

const dangerous = ['delete', 'wipe', 'forget', 'unplan'];
const warnings = [60, 30, 15, 10, 5, 1];

export function Ask({ question, server, data, nameOf, onClose, onDone }: Props) {
    const { t, locale, dir } = useWords();
    const form = useId();
    const { what } = question;
    const profile = data.profile;
    const save = 'save' in question ? question.save : undefined;
    const kept = 'kept' in question ? question.kept : undefined;
    const plan = 'plan' in question ? question.plan : undefined;
    const running = data.state !== 'offline';

    const [name, setName] = useState(() => (what === 'rename' ? (save!.current ? (save!.label ?? '') : save!.name) : what === 'copy' ? `${save!.current ? (save!.label ?? 'save') : save!.name} 2` : ''));
    const [degree, setDegree] = useState(plan?.degree ?? profile?.wipes[0] ?? 'all');
    const [file, setFile] = useState<File | null>(null);
    const [percent, setPercent] = useState<number | null>(null);
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState<string | null>(null);
    const stopUpload = useRef<AbortController | null>(null);
    useEffect(() => () => stopUpload.current?.abort(), []);

    const [rule, setRule] = useState<Rule>(plan?.rule ?? { type: 'monthly', weekday: 4, nth: 1, time: '19:00', zone: Intl.DateTimeFormat().resolvedOptions().timeZone });
    const [minutes, setMinutes] = useState<number[]>(plan?.minutes ?? (profile?.warns ? [30, 10, 1] : []));
    const [start, setStart] = useState(plan?.start ?? true);
    const [on, setOn] = useState(plan?.on ?? true);

    const [game, setGame] = useState(data.own ? 'own' : (profile?.id ?? 'auto'));
    const [own, setOwn] = useState<Own>(data.own ?? { name: '', shape: 'folders', folder: '', ending: '', variable: '', save: '', warn: '' });

    const preview = useQuery({ queryKey: ['savex', server, 'preview', save?.name, degree], queryFn: () => api.preview(server, save!.name, degree), enabled: what === 'wipe', retry: false, gcTime: 0 });

    // A save that is not the one in use can be worked on while the server runs; the panel decides, this only says it before.
    const stops =
        running &&
        (what === 'create' || what === 'switch' || what === 'back' || (!!save && save.active !== false && !save.shelved && !(profile?.shape === 'fixed' && what === 'rename')));

    const ready =
        !busy &&
        (['rename', 'copy', 'create'].includes(what) ? name.trim() !== '' : true) &&
        (what !== 'import' || (file !== null && name.trim() !== '' && file.size <= data.limits.upload)) &&
        (what !== 'wipe' || (preview.data?.length ?? 0) > 0) &&
        (what !== 'plan' || rule.type !== 'biweekly' || !!rule.first) &&
        (what !== 'game' || game !== 'own' || (own.name.trim() !== '' && own.folder.trim() !== '' && (own.shape !== 'files' || !!own.ending)));

    const fail = (error: unknown) => {
        const refused = stopOf(error);
        setFailed(refused ? t(`stops.${refused.stop}`, { detail: apart(refused.detail) }) : httpErrorToHuman(error));
    };

    const go = async () => {
        if (!ready) return;
        setBusy(true);
        setFailed(null);
        const stop = stops;
        try {
            let job: Job | undefined;
            if (what === 'create') job = (await api.post(server, '/create', { name: name.trim(), stop })).job;
            else if (what === 'switch' || what === 'delete' || what === 'pack') job = (await api.post(server, `/${what}`, { save: save!.name, stop })).job;
            else if (what === 'rename' || what === 'copy') job = (await api.post(server, `/${what}`, { save: save!.name, name: name.trim(), stop })).job;
            else if (what === 'wipe') job = (await api.post(server, '/wipe', { save: save!.name, degree, seen: preview.data!.map((one) => one.path), stop })).job;
            else if (what === 'back') job = (await api.post(server, `/kept/${kept!.id}`, { stop })).job;
            else if (what === 'forget') await api.remove(server, `/kept/${kept!.id}`);
            else if (what === 'unplan') await api.remove(server, `/plans/${plan!.id}`);
            else if (what === 'plan') {
                const clean =
                    rule.type === 'biweekly'
                        ? { type: rule.type, first: rule.first, time: rule.time, zone: rule.zone }
                        : { type: rule.type, weekday: rule.weekday, time: rule.time, zone: rule.zone, ...(rule.type === 'monthly' ? { nth: rule.nth } : {}) };
                await api.post(server, '/plans', { id: plan?.id, degree, rule: clean, minutes, start, on });
            } else if (what === 'game') {
                await api.post(server, '/profile', game === 'own' ? { own } : { game: game === 'auto' ? null : game });
            } else {
                const upload = await api.upload(server);
                stopUpload.current = new AbortController();
                await send(upload.url, upload.folder, file!, setPercent, stopUpload.current.signal);
                job = (await api.post(server, '/import', { folder: upload.folder, file: file!.name, name: name.trim() })).job;
            }
            onDone(job);
        } catch (error) {
            if ((error as Error)?.name !== 'AbortError') fail(error);
            setBusy(false);
            setPercent(null);
        }
    };

    const harmless = what === 'forget' || what === 'unplan' || what === 'plan' || what === 'game';

    return (
        <Dialog open onClose={onClose} preventExternalClose={busy} title={(dir === 'rtl' ? '\u2067' : '\u2068') + t(`ask.${what}`, { name: apart(save ? nameOf(save) : (kept?.save ?? '')) }) + '\u2069'}>
            <form
                id={form}
                dir={dir}
                className='savex-form'
                onSubmit={(event) => {
                    event.preventDefault();
                    void go();
                }}
            >
                {what !== 'game' && what !== 'plan' && <p className='savex-quiet'>{t(`tell.${what}`)}</p>}

                {(what === 'rename' || what === 'copy' || what === 'create' || what === 'import') && (
                    <Field label={t('name')} note={profile?.shape === 'nested' ? t('name_two') : undefined}>
                        {(id) => <Input id={id} value={name} maxLength={100} autoComplete='off' spellCheck={false} dir='auto' disabled={busy} onChange={(event) => setName(event.currentTarget.value)} />}
                    </Field>
                )}
                {what === 'import' && (
                    <Field label={t('file')} note={t('file_note', { most: bytes(data.limits.upload) })}>
                        {(id) => (
                            <label className={`savex-file${file ? ' savex-file-set' : ''}`}>
                                <input
                                    id={id}
                                    type='file'
                                    accept={['.zip', '.tar.gz', '.tgz', profile?.ending ? `.${profile.ending}` : ''].filter(Boolean).join(',')}
                                    disabled={busy}
                                    onChange={(event) => {
                                        const chosen = event.currentTarget.files?.[0] ?? null;
                                        setFile(chosen);
                                        if (chosen && name === '') setName(chosen.name.replace(/\.(tar\.gz|[A-Za-z0-9]+)$/i, ''));
                                        setFailed(chosen && chosen.size > data.limits.upload ? t('stops.large', { detail: String(Math.floor(data.limits.upload / 1048576)) }) : null);
                                    }}
                                />
                                <bdi>{file ? file.name : t('file_choose')}</bdi>
                                {file && <span className='savex-quiet'>{bytes(file.size)}</span>}
                            </label>
                        )}
                    </Field>
                )}

                {(what === 'wipe' || what === 'plan') && profile && (
                    <fieldset className='savex-degrees'>
                        <legend>{t('degree_legend')}</legend>
                        {profile.wipes.map((one) => (
                            <label key={one} className={`savex-degree${degree === one ? ' savex-degree-on' : ''}`}>
                                <input type='radio' name='degree' className='savex-sr' checked={degree === one} onChange={() => setDegree(one)} />
                                <strong>{t(`degree.${one}`)}</strong>
                                <span className='savex-quiet'>{t(`degree_text.${one}`)}</span>
                            </label>
                        ))}
                    </fieldset>
                )}
                {what === 'wipe' && (
                    <div className='savex-goes' aria-live='polite'>
                        <h3>{t('goes')}</h3>
                        {preview.isPending ? (
                            <Spinner size='small' />
                        ) : preview.isError ? (
                            <p className='savex-alarm'>{httpErrorToHuman(preview.error)}</p>
                        ) : preview.data.length === 0 ? (
                            <p className='savex-quiet'>{t('stops.nothing')}</p>
                        ) : (
                            <ul>
                                {preview.data.map((one) => (
                                    <li key={one.path}>
                                        <bdi dir='ltr' className='savex-path'>
                                            {one.path}
                                            {one.folder ? '/' : ''}
                                        </bdi>
                                        <span>{bytes(one.size)}</span>
                                    </li>
                                ))}
                            </ul>
                        )}
                        {profile!.keeps.length > 0 && <p className='savex-quiet'>{t('stays', { list: new Intl.ListFormat(locale).format(profile!.keeps.map((one) => t(`keep.${one}`))) })}</p>}
                    </div>
                )}

                {what === 'plan' && (
                    <>
                        <div className='savex-two'>
                            <Field label={t('plan.every')}>
                                {(id) => <Select id={id} value={rule.type} onChange={(value) => setRule({ ...rule, type: value as Rule['type'] })} options={(['weekly', 'biweekly', 'monthly'] as const).map((one) => ({ value: one, label: t(`plan.${one}`) }))} />}
                            </Field>
                            {rule.type === 'biweekly' ? (
                                <Field label={t('plan.first')}>{(id) => <Input id={id} type='date' required value={rule.first ?? ''} onChange={(event) => setRule({ ...rule, first: event.currentTarget.value })} />}</Field>
                            ) : (
                                <Field label={t('plan.day')}>
                                    {(id) => (
                                        <Select
                                            id={id}
                                            value={String(rule.weekday ?? 4)}
                                            onChange={(value) => setRule({ ...rule, weekday: Number(value) })}
                                            options={[0, 1, 2, 3, 4, 5, 6].map((day) => ({ value: String(day), label: new Intl.DateTimeFormat(locale, { weekday: 'long', timeZone: 'UTC' }).format(Date.UTC(2023, 0, 1 + day)) }))}
                                        />
                                    )}
                                </Field>
                            )}
                            {rule.type === 'monthly' && (
                                <Field label={t('plan.which')}>
                                    {(id) => <Select id={id} value={String(rule.nth ?? 1)} onChange={(value) => setRule({ ...rule, nth: Number(value) })} options={[1, 2, 3, 4, -1].map((one) => ({ value: String(one), label: t(`plan.nth.${one === -1 ? 'last' : one}`) }))} />}
                                </Field>
                            )}
                            <Field label={t('plan.time')} note={rule.zone}>
                                {(id, note) => <Input id={id} aria-describedby={note} type='time' required value={rule.time} onChange={(event) => setRule({ ...rule, time: event.currentTarget.value })} />}
                            </Field>
                        </div>
                        {profile?.warns ? (
                            <fieldset className='savex-minutes'>
                                <legend>{t('plan.warn')}</legend>
                                {warnings.map((one) => (
                                    <label key={one} className={minutes.includes(one) ? 'savex-minute savex-minute-on' : 'savex-minute'}>
                                        <input type='checkbox' className='savex-sr' checked={minutes.includes(one)} onChange={() => setMinutes(minutes.includes(one) ? minutes.filter((other) => other !== one) : [...minutes, one])} />
                                        {t('plan.minutes', { minutes: count(one, locale) })}
                                    </label>
                                ))}
                            </fieldset>
                        ) : (
                            <p className='savex-note'>{t('note.no_warn')}</p>
                        )}
                        <Switch checked={start} onChange={setStart} label={t('plan.start')} controlPosition='end' />
                        <Switch checked={on} onChange={setOn} label={t('plan.on')} controlPosition='end' />
                        <p className='savex-quiet'>{t('plan.what', { days: count(data.keep, locale) })}</p>
                    </>
                )}

                {what === 'game' && (
                    <>
                        <Field label={t('game')}>
                            {(id) => <Select id={id} value={game} onChange={(value) => setGame(String(value))} options={[{ value: 'auto', label: t('game_auto') }, ...data.games.map((one) => ({ value: one.id, label: one.game })), { value: 'own', label: t('game_own') }]} />}
                        </Field>
                        {game === 'own' && (
                            <>
                                <Field label={t('own.name')}>{(id) => <Input id={id} value={own.name} maxLength={40} onChange={(event) => setOwn({ ...own, name: event.currentTarget.value })} />}</Field>
                                <Field label={t('own.shape')}>
                                    {(id) => <Select id={id} value={own.shape} onChange={(value) => setOwn({ ...own, shape: value as Own['shape'] })} options={(['folders', 'files', 'fixed'] as const).map((one) => ({ value: one, label: t(`own.${one}`) }))} />}
                                </Field>
                                <Field label={t('own.folder')} note={t('own.folder_note')}>{(id, note) => <Input id={id} aria-describedby={note} dir='ltr' value={own.folder} maxLength={200} spellCheck={false} onChange={(event) => setOwn({ ...own, folder: event.currentTarget.value.trim() })} />}</Field>
                                {own.shape === 'files' && <Field label={t('own.ending')}>{(id) => <Input id={id} dir='ltr' value={own.ending ?? ''} maxLength={21} placeholder='sav' onChange={(event) => setOwn({ ...own, ending: event.currentTarget.value.replace(/^\./, '').trim() })} />}</Field>}
                                <Field label={t('own.variable')} note={t('own.variable_note')}>{(id, note) => <Input id={id} aria-describedby={note} dir='ltr' value={own.variable ?? ''} maxLength={61} onChange={(event) => setOwn({ ...own, variable: event.currentTarget.value.toUpperCase().trim() })} />}</Field>
                                <Field label={t('own.save')}>{(id) => <Input id={id} dir='ltr' value={own.save ?? ''} maxLength={100} onChange={(event) => setOwn({ ...own, save: event.currentTarget.value })} />}</Field>
                                <Field label={t('own.warn')} note={t('own.warn_note', { text: '{text}' })}>{(id, note) => <Input id={id} aria-describedby={note} dir='ltr' value={own.warn ?? ''} maxLength={100} onChange={(event) => setOwn({ ...own, warn: event.currentTarget.value })} />}</Field>
                            </>
                        )}
                        <p className='savex-note'>{t('game_note')}</p>
                    </>
                )}

                {stops && !harmless && <p className='savex-note'>{t('stops_server')}</p>}
                {percent !== null && (
                    <div role='status'>
                        <div className='savex-track' aria-hidden>
                            <span style={{ transform: `scaleX(${percent / 100})` }} />
                        </div>
                        {t(percent < 100 ? 'sending' : 'checking', { percent: Math.floor(percent) })}
                    </div>
                )}
                {failed && (
                    <p className='savex-alarm' role='alert'>
                        {failed}
                    </p>
                )}
            </form>
            <Dialog.Footer>
                <Button.Text
                    disabled={busy && percent === null}
                    onClick={() => {
                        stopUpload.current?.abort();
                        onClose();
                    }}
                >
                    {t('cancel')}
                </Button.Text>
                <Button type='submit' form={form} color={dangerous.includes(what) ? 'red' : undefined} disabled={!ready} isLoading={busy}>
                    {stops && !harmless ? t('go_stopped', { action: t(`go.${what}`) }) : t(`go.${what}`)}
                </Button>
            </Dialog.Footer>
        </Dialog>
    );
}

function Field({ label, note, children }: { label: string; note?: string; children: (id: string, note?: string) => ReactNode }) {
    const id = useId();
    return (
        <div className='savex-field'>
            <label htmlFor={id}>{label}</label>
            {children(id, note ? `${id}-note` : undefined)}
            {note && <small id={`${id}-note`}>{note}</small>}
        </div>
    );
}
