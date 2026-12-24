import { useEffect, useRef, useState } from 'react';
import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, httpErrorToHuman, PageHeading, ServerContentBlock, Spinner, toast, useCurrentServerRequired } from '@pterodactyl/sdk';
import { api, type Job, type Save } from './api';
import { Ask, type Question } from './Ask';
import { ago, apart, bytes, count, exactly, useWords } from './words';

/** Why the panel said no, when it said it in our words. */
const stopOf = (error: unknown): string | undefined => (error as { response?: { data?: { stop?: string } } })?.response?.data?.stop;

export default function Page() {
    const { uuid, identifier } = useCurrentServerRequired().attributes;
    const { t, locale, dir, silent } = useWords();
    const client = useQueryClient();
    const [question, setQuestion] = useState<Question | null>(null);

    const page = useQuery({ queryKey: ['savex', uuid, 'page'], queryFn: () => api.page(uuid), placeholderData: keepPreviousData, refetchInterval: 60_000 });
    const now = useQuery({ queryKey: ['savex', uuid, 'now'], queryFn: () => api.now(uuid), enabled: page.data !== undefined, refetchInterval: (query) => (query.state.data?.job ? 2000 : 15_000) });
    const fresher = now.data !== undefined && now.dataUpdatedAt > page.dataUpdatedAt;
    const job = fresher ? now.data.job : (page.data?.job ?? null);
    const history = fresher ? now.data.history : (page.data?.history ?? []);

    const last = useRef<number | null>(null);
    useEffect(() => {
        if (last.current !== null && last.current !== job?.id) void client.invalidateQueries({ queryKey: ['savex', uuid] });
        last.current = job?.id ?? null;
    }, [job?.id, client, uuid]);

    const data = page.data;
    const nameOf = (save: Save) => (save.current ? (save.label ?? t('current')) : save.name);
    const shownName = (name: string) => apart(name === 'current' ? t('current') : name);

    // No ServerContentBlock while there are no words: it puts the name of the server before the title it is given, on every pass.
    if (silent)
        return (
            <div className='savex-wait'>
                <Spinner size='large' />
            </div>
        );

    const busy = job !== null;
    const full = !!data && data.limits.saves > 0 && data.saves.length >= data.limits.saves;
    const inUse = data?.saves.find((one) => one.active === true);
    const own = data?.can.own && data.can.change;

    return (
        <ServerContentBlock title={t('title')}>
            <div dir={dir} className='savex-page'>
                <PageHeading
                    title={t('title')}
                    description={t('about')}
                    actions={
                        data?.profile && data.can.change ? (
                            <div className='savex-actions'>
                                <Button color='grey' isSecondary disabled={busy || full} onClick={() => setQuestion({ what: 'import' })}>
                                    {t('do.import')}
                                </Button>
                                {data.profile.create && data.can.switch && (
                                    <Button disabled={busy || full} onClick={() => setQuestion({ what: 'create' })}>
                                        {t('do.create')}
                                    </Button>
                                )}
                            </div>
                        ) : undefined
                    }
                />
                {page.isError && !data ? (
                    <div role='alert' className='savex-box savex-row'>
                        <p>
                            {t('unread')} {stopOf(page.error) ? t(`stops.${stopOf(page.error)}`, { detail: '' }) : httpErrorToHuman(page.error)}
                        </p>
                        <Button color='grey' isSecondary onClick={() => void page.refetch()}>
                            {t('again')}
                        </Button>
                    </div>
                ) : !data ? (
                    <div aria-busy='true' aria-label={t('loading')}>
                        <div className='savex-ghost savex-ghost-head' />
                        <div className='savex-list'>
                            <div className='savex-ghost' />
                            <div className='savex-ghost' />
                        </div>
                    </div>
                ) : (
                    <>
                        {data.elsewhere && (
                            <div className='savex-box savex-row savex-elsewhere'>
                                <p>{t('elsewhere', { game: data.elsewhere.game })}</p>
                                {data.elsewhere.page && (
                                    <a className='savex-link' href={`/server/${identifier}/${data.elsewhere.page}`}>
                                        {t('elsewhere_open', { game: data.elsewhere.game })}
                                    </a>
                                )}
                            </div>
                        )}
                        {data.profile ? (
                            <div className='savex-box savex-row savex-overview'>
                                <div>
                                    <h2 className='savex-game'>
                                        <bdi>{data.profile.game}</bdi>
                                    </h2>
                                    <p className='savex-state'>
                                        <span aria-hidden className={`savex-dot${data.state === 'running' ? ' savex-dot-on' : ''}`} />
                                        {t(data.state === 'running' ? 'server_on' : data.state === 'offline' ? 'server_off' : 'server_busy')}
                                        {inUse && <span>{t('in_use_name', { name: apart(nameOf(inUse)) })}</span>}
                                    </p>
                                    <p className='savex-quiet'>
                                        {t(data.limits.saves > 0 ? 'how_many_of' : 'how_many', { count: count(data.saves.length, locale), most: count(data.limits.saves, locale), size: bytes(data.saves.reduce((sum, one) => sum + one.size, 0)) })}
                                    </p>
                                    <p className='savex-quiet'>
                                        {t('where')} <bdi dir='ltr' className='savex-path'>{data.profile.root}</bdi>
                                    </p>
                                </div>
                                {own && (
                                    <div className='savex-actions'>
                                        <Button color='grey' isSecondary disabled={busy} onClick={() => setQuestion({ what: 'game' })}>
                                            {t('do.game')}
                                        </Button>
                                    </div>
                                )}
                            </div>
                        ) : (
                            !data.elsewhere && (
                                <div className='savex-box savex-empty'>
                                    <h2>{t('no_game')}</h2>
                                    <p>{t(own ? 'no_game_text' : 'no_game_ask')}</p>
                                    {own && <Button onClick={() => setQuestion({ what: 'game' })}>{t('do.game')}</Button>}
                                </div>
                            )
                        )}
                        {data.profile?.notes.map((note) => (
                            <p key={note} className='savex-note'>
                                {t(`note.${note}`)}
                            </p>
                        ))}

                        {job && (
                            <div className='savex-box savex-progress' role='status'>
                                <div className='savex-row'>
                                    <p>
                                        <strong>{t(`doing.${job.kind}`, { name: shownName(job.save) })}</strong> <span className='savex-quiet'>{t(`step.${job.step}`)}</span>
                                    </p>
                                    {job.cancel && (
                                        <Button color='grey' isSecondary disabled={job.cancelling} onClick={() => void api.post(uuid, '/cancel').then(() => client.invalidateQueries({ queryKey: ['savex', uuid] }))}>
                                            {t('cancel')}
                                        </Button>
                                    )}
                                </div>
                                <div className='savex-track' aria-hidden>
                                    <span style={{ transform: `scaleX(${job.percent / 100})` }} />
                                </div>
                            </div>
                        )}
                        {!job && history[0] && <Outcome job={history[0]} server={uuid} may={data.can.download} name={shownName(history[0].save)} />}

                        {data.profile && data.saves.length === 0 && (
                            <div className='savex-box savex-empty'>
                                <h2>{t('empty')}</h2>
                                <p>{t('empty_text')}</p>
                                {data.can.change && (
                                    <Button disabled={busy} onClick={() => setQuestion({ what: 'import' })}>
                                        {t('do.import')}
                                    </Button>
                                )}
                            </div>
                        )}
                        <ul className='savex-list'>
                            {data.saves.map((save) => (
                                <li key={save.name} className={`savex-box savex-save${save.active ? ' savex-save-active' : ''}`}>
                                    <div className='savex-save-head'>
                                        <h3 className='savex-save-name'>
                                            <bdi>{nameOf(save)}</bdi>
                                        </h3>
                                        {save.active && (
                                            <span className='savex-state'>
                                                <span aria-hidden className='savex-dot savex-dot-on' />
                                                {t('in_use')}
                                            </span>
                                        )}
                                        {save.shelved && <span className='savex-quiet'>{t('shelved')}</span>}
                                    </div>
                                    <dl className='savex-facts'>
                                        <div>
                                            <dt>{t('size')}</dt>
                                            <dd>{bytes(save.size)}</dd>
                                        </div>
                                        <div>
                                            <dt>{t('played')}</dt>
                                            <dd title={save.played ? exactly(save.played * 1000, locale) : undefined}>{save.played ? ago(save.played, locale) : t('unknown')}</dd>
                                        </div>
                                        <div>
                                            <dt>{t('files')}</dt>
                                            <dd>{count(save.files, locale)}</dd>
                                        </div>
                                        {save.version && (
                                            <div>
                                                <dt>{t('version')}</dt>
                                                <dd>
                                                    <bdi dir='ltr'>{save.version.version}</bdi>
                                                </dd>
                                            </div>
                                        )}
                                        {save.version?.hours !== undefined && (
                                            <div>
                                                <dt>{t('hours')}</dt>
                                                <dd>{count(save.version.hours, locale)}</dd>
                                            </div>
                                        )}
                                    </dl>
                                    <div className='savex-actions'>
                                        {data.can.switch && data.profile!.switch && save.active !== true && (
                                            <Button isSecondary disabled={busy} onClick={() => setQuestion({ what: 'switch', save })}>
                                                {t('do.switch')}
                                            </Button>
                                        )}
                                        {data.can.change && (
                                            <>
                                                <Button color='grey' isSecondary disabled={busy || full} onClick={() => setQuestion({ what: 'copy', save })}>
                                                    {t('do.copy')}
                                                </Button>
                                                <Button color='grey' isSecondary disabled={busy} onClick={() => setQuestion({ what: 'rename', save })}>
                                                    {t('do.rename')}
                                                </Button>
                                            </>
                                        )}
                                        {data.can.download && (
                                            <Button color='grey' isSecondary disabled={busy} onClick={() => setQuestion({ what: 'pack', save })}>
                                                {t('do.pack')}
                                            </Button>
                                        )}
                                        {data.can.delete && data.profile!.wipes.length > 0 && !save.shelved && (
                                            <Button color='red' isSecondary disabled={busy} onClick={() => setQuestion({ what: 'wipe', save })}>
                                                {t('do.wipe')}
                                            </Button>
                                        )}
                                        {data.can.delete && (save.active !== true || data.profile!.shape === 'fixed') && (
                                            <Button color='red' isSecondary disabled={busy} onClick={() => setQuestion({ what: 'delete', save })}>
                                                {t('do.delete')}
                                            </Button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>

                        {data.profile && data.profile.wipes.length > 0 && data.limits.planned > 0 && (data.can.plan || data.plans.length > 0) && (
                            <section className='savex-box savex-section'>
                                <div className='savex-row'>
                                    <div>
                                        <h2>{t('plans')}</h2>
                                        <p className='savex-quiet'>{t('plans_text')}</p>
                                    </div>
                                    {data.can.plan && (
                                        <div className='savex-actions'>
                                            <Button color='grey' isSecondary disabled={data.plans.length >= data.limits.planned} onClick={() => setQuestion({ what: 'plan' })}>
                                                {t('do.plan')}
                                            </Button>
                                        </div>
                                    )}
                                </div>
                                <ul className='savex-rows'>
                                    {data.plans.map((plan) => (
                                        <li key={plan.id} className='savex-row'>
                                            <div>
                                                <p className='savex-state'>
                                                    <span aria-hidden className={`savex-dot${plan.on ? ' savex-dot-on' : ''}`} />
                                                    <strong>{t(`degree.${plan.degree}`)}</strong>
                                                    <span>{t(`plan.${plan.rule.type}`)}</span>
                                                </p>
                                                <p className='savex-quiet'>{plan.on && plan.next[0] ? t('plan.next', { date: exactly(plan.next[0], locale) }) : t('plan.off')}</p>
                                                {plan.last && plan.last !== 'ok' && <p className='savex-quiet'>{t(`plan.last.${plan.last}`)}</p>}
                                            </div>
                                            {data.can.plan && (
                                                <div className='savex-actions'>
                                                    <Button color='grey' isSecondary onClick={() => setQuestion({ what: 'plan', plan })}>
                                                        {t('do.change')}
                                                    </Button>
                                                    <Button color='red' isSecondary onClick={() => setQuestion({ what: 'unplan', plan })}>
                                                        {t('do.delete')}
                                                    </Button>
                                                </div>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        )}

                        {data.kept.length > 0 && (
                            <section className='savex-box savex-section'>
                                <h2>{t('kept')}</h2>
                                <p className='savex-quiet'>{data.keep > 0 ? t('kept_days', { days: count(data.keep, locale) }) : t('kept_ever')}</p>
                                <ul className='savex-rows'>
                                    {data.kept.map((one) => (
                                        <li key={one.id} className='savex-row'>
                                            <div>
                                                <p>
                                                    <strong>
                                                        <bdi>{shownName(one.save)}</bdi>
                                                    </strong>{' '}
                                                    {t(`did.${one.kind}`)}
                                                </p>
                                                <p className='savex-quiet'>
                                                    {t('by', { name: apart(one.by), date: exactly(one.at, locale) })} {one.size > 0 && <span className='savex-size'>{bytes(one.size)}</span>}
                                                </p>
                                            </div>
                                            <div className='savex-actions'>
                                                {data.can.change && (
                                                    <Button isSecondary disabled={busy} onClick={() => setQuestion({ what: 'back', kept: one })}>
                                                        {t('do.back')}
                                                    </Button>
                                                )}
                                                {data.can.delete && (
                                                    <Button color='red' isSecondary disabled={busy} onClick={() => setQuestion({ what: 'forget', kept: one })}>
                                                        {t('do.forget')}
                                                    </Button>
                                                )}
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        )}
                    </>
                )}
            </div>
            {question && data && (
                <Ask
                    question={question}
                    server={uuid}
                    data={data}
                    nameOf={nameOf}
                    onClose={() => setQuestion(null)}
                    onDone={(started?: Job) => {
                        setQuestion(null);
                        if (!started) toast.success(t('done'));
                        void client.invalidateQueries({ queryKey: ['savex', uuid] });
                    }}
                />
            )}
        </ServerContentBlock>
    );
}

/** How the last thing went, for a quarter of an hour, and the archive that waits to be fetched. */
function Outcome({ job, server, may, name }: { job: Job; server: string; may: boolean; name: string }) {
    const { t } = useWords();
    const recent = job.finished !== null && Date.now() - new Date(job.finished).getTime() < 900_000;
    const archive = job.archive !== null && may;
    if (!recent && !archive) return null;
    const bad = job.status === 'failed' || job.note === 'no_answer';
    return (
        <div className={`savex-box savex-row savex-outcome${bad ? ' savex-outcome-bad' : ''}`} role={bad ? 'alert' : 'status'}>
            <p>
                {job.note && job.note !== 'cancelled'
                    ? `${t(`stops.${job.note}`, { detail: apart(job.detail ?? '') })} ${job.status === 'failed' && !['stuck', 'left', 'half', 'held'].includes(job.note) ? t('safe') : ''}`
                    : t(job.status === 'done' ? `done_${job.kind}` : 'cancelled', { name })}
            </p>
            {archive && (
                <div className='savex-actions'>
                    <Button
                        onClick={() =>
                            void api
                                .link(server, job.id)
                                .then((url) => window.location.assign(url))
                                .catch((error) => toast.error(httpErrorToHuman(error)))
                        }
                    >
                        {t('do.fetch')}
                    </Button>
                </div>
            )}
        </div>
    );
}
