import assert from 'node:assert/strict';
import test from 'node:test';
import { readFileSync } from 'node:fs';
import ts from 'typescript';
import { scenes } from '../../resources/js/pages/lecture/scenes.ts';
import { architectureScenes } from '../../resources/js/pages/lecture/architecture-scenes.ts';
import { institutionsScenes } from '../../resources/js/pages/lecture/institutions-scenes.ts';
import {
    ecosystemsDuration,
    ecosystemsScenes,
} from '../../resources/js/pages/lecture/ecosystems-scenes.ts';
import * as flow from '../../resources/js/pages/lecture/presentation.ts';

const firstMapSlide = scenes.findIndex((scene) => scene.kind === 'map');
const portraitSlide = scenes.findIndex((scene) => scene.kind === 'portrait');
const quizSlide = scenes.findIndex((scene) => scene.poll === 'exchange');

test('architecture has two hour-long topics and revisits the map for settlement', () => {
    const firstTopic = architectureScenes.filter((scene) => scene.block < 2);
    const secondTopic = architectureScenes.filter((scene) => scene.block === 2);
    assert.equal(
        firstTopic.reduce((sum, scene) => sum + scene.minutes, 0),
        60,
    );
    assert.equal(
        secondTopic.reduce((sum, scene) => sum + scene.minutes, 0),
        60,
    );
    assert.deepEqual(
        firstTopic
            .filter((scene) => scene.kind === 'map')
            .map((scene) => scene.stage),
        [0, 1, 2, 3, 4, 5, 6],
    );
    const institutions = firstTopic.find(
        (scene) => scene.kind === 'architecture-sequence',
    );
    assert.ok(
        firstTopic.indexOf(institutions) <
            firstTopic.findIndex((scene) => scene.kind === 'map'),
    );
    assert.deepEqual(
        institutions.cards.slice(-3).map(([title]) => title),
        ['Институты', 'Почему правило соблюдают?', 'Трансакционные издержки'],
    );
    assert.equal(flow.stepCount(institutions), institutions.cards.length);
    assert.equal(secondTopic.find((scene) => scene.kind === 'map').stage, 7);
    const sequence = secondTopic.find(
        (scene) => scene.kind === 'architecture-sequence',
    );
    assert.equal(flow.stepCount(sequence), sequence.cards.length);
    assert.equal(
        flow.stepCount(
            secondTopic.find((scene) => scene.kind === 'architecture-netting'),
        ),
        2,
    );
    assert.equal(secondTopic.at(-1).kind, 'finish');
});

test('the standalone lecture keeps its timing, polls, and links into the first topic', () => {
    assert.equal(institutionsScenes.length, 17);
    assert.equal(
        institutionsScenes.reduce((total, scene) => total + scene.minutes, 0),
        60,
    );
    assert.equal(institutionsScenes.at(-1).kind, 'finish');
    assert.deepEqual(
        institutionsScenes
            .filter((scene) => scene.poll)
            .map((scene) => scene.poll),
        ['institutions_influence', 'institutions_ecosystem'],
    );
    for (const scene of institutionsScenes) {
        if (scene.recap)
            assert.ok(architectureScenes[scene.recap.slide - 1].block < 2);
        if (scene.poll) assert.equal(flow.stepCount(scene), 4);
    }
});

test('the revised deck omits the cashflow quiz and financial statements scenes', () => {
    assert.equal(scenes.length, 25);
    assert.equal(
        scenes.some((scene) => scene.poll === 'cashflow'),
        false,
    );
    assert.equal(
        scenes.some((scene) => scene.kind === 'statements'),
        false,
    );
    const funding = scenes.findIndex((scene) => scene.kind === 'funding');
    assert.equal(scenes[funding + 1].kind, 'pitch');
    assert.equal(scenes.at(-1).kind, 'finish');
});
test('three audience questions and their combined portrait precede the market map', () => {
    assert.deepEqual(
        scenes.slice(1, 4).map((scene) => scene.poll),
        ['profession', 'savings_rate', 'financial_level'],
    );
    assert.ok(
        scenes
            .slice(1, 4)
            .every((scene) => scene.kind === 'poll' && scene.block === 0),
    );
    assert.equal(portraitSlide, 4);
    assert.equal(firstMapSlide, portraitSlide + 1);
    assert.equal(flow.stepCount(scenes[portraitSlide]), 1);
    assert.equal(scenes[portraitSlide].poll, undefined);
    assert.equal(
        scenes.some((scene) => scene.poll === 'experience'),
        false,
    );
});
test('ordinary quizzes keep separate waiting, open, closed and results steps', () => {
    for (const scene of scenes.filter(
        (s) => s.poll && !flow.isPortraitPoll(s),
    )) {
        assert.deepEqual(
            Array.from(
                { length: flow.stepCount(scene) },
                (_, i) => flow.presentationTarget(scene, i).phase,
            ),
            ['waiting', 'open', 'closed', 'results'],
        );
    }
});
test('portrait questions auto-open in one step and lead directly to combined results', () => {
    let position = { slide: 0, step: 0 };
    for (const questionId of [
        'profession',
        'savings_rate',
        'financial_level',
    ]) {
        position = flow.movePosition(scenes, position, 1);
        const scene = scenes[position.slide];
        assert.equal(flow.stepCount(scene), 1);
        assert.equal(position.step, 0);
        assert.deepEqual(flow.presentationTarget(scene, 0), {
            questionId,
            phase: 'open',
        });
        assert.equal(
            flow.nextCue(scene, 0),
            questionId === 'financial_level'
                ? 'Показать портрет'
                : 'Следующий вопрос',
        );
    }
    position = flow.movePosition(scenes, position, 1);
    assert.deepEqual(position, { slide: portraitSlide, step: 0 });
    assert.deepEqual(flow.presentationTarget(scenes[position.slide], 0), {
        questionId: null,
        phase: 'portrait',
    });
});
test('complete forward run includes all scenes, all four money routes, and explicit finish', () => {
    let p = { slide: 0, step: 0 };
    const positions = [];
    for (
        let i = 0;
        i <= scenes.reduce((total, scene) => total + flow.stepCount(scene), 0);
        i++
    ) {
        positions.push(p);
        const next = flow.movePosition(scenes, p, 1);
        if (JSON.stringify(next) === JSON.stringify(p)) break;
        p = next;
    }
    assert.equal(
        positions.length,
        scenes.reduce((n, s) => n + flow.stepCount(s), 0),
    );
    assert.equal(
        positions.filter((p) => scenes[p.slide].stage === 7).length,
        16,
    );
    assert.deepEqual(
        [...new Set(positions.map((p) => p.slide))],
        scenes.map((_, i) => i),
    );
    assert.deepEqual(positions.at(-1), { slide: scenes.length - 1, step: 1 });
    assert.equal(
        scenes.reduce((sum, s) => sum + s.minutes, 0),
        40,
    );
});
test('backward navigation never reveals an unanswered poll', () => {
    assert.deepEqual(
        flow.movePosition(scenes, { slide: portraitSlide, step: 0 }, -1),
        {
            slide: portraitSlide - 1,
            step: 0,
        },
    );
    assert.deepEqual(
        flow.movePosition(scenes, { slide: 1, step: 3 }, -1, true),
        { slide: 0, step: 0 },
    );
});
test('revealed quiz answers restore results while portrait questions retain their only step', () => {
    assert.deepEqual(
        flow.confirmedPosition(
            { slide: quizSlide, step: 0 },
            scenes[quizSlide],
            {
                question: { id: 'exchange' },
                revealed: true,
            },
        ),
        { slide: quizSlide, step: 3 },
    );
    for (let slide = 1; slide < portraitSlide; slide++) {
        assert.deepEqual(
            flow.confirmedPosition({ slide, step: 3 }, scenes[slide], {
                question: { id: scenes[slide].poll },
                revealed: true,
            }),
            { slide, step: 0 },
        );
    }
});
test('clicker keys, bounded URL steps and content poll clearing', () => {
    for (const key of ['ArrowRight', 'ArrowDown', 'PageDown', ' ', 'Enter'])
        assert.equal(flow.clickerDirection(key), 1);
    for (const key of ['ArrowLeft', 'ArrowUp', 'PageUp', 'Backspace'])
        assert.equal(flow.clickerDirection(key), -1);
    assert.equal(flow.clickerDirection('Escape'), null);
    assert.deepEqual(flow.positionFromHash('#slide-11-step-12'), {
        slide: 10,
        step: 11,
    });
    assert.deepEqual(flow.clampPosition(scenes, { slide: 100, step: 100 }), {
        slide: scenes.length - 1,
        step: 1,
    });
    assert.deepEqual(flow.presentationTarget(scenes[firstMapSlide], 0), {
        questionId: null,
        phase: 'waiting',
    });
});

// Exercise the real hook's asynchronous transitions with a deterministic hook host.
// React rendering is covered separately by the component SSR checks.
function harness(initialRoom, handler, savedEntries = [], deckScenes = scenes) {
    const state = [];
    let cursor = 0;
    let room = initialRoom;
    const sent = [];
    const storage = new Map(savedEntries);
    globalThis.sessionStorage = {
        getItem: (k) => storage.get(k) ?? null,
        setItem: (k, v) => storage.set(k, v),
        removeItem: (k) => storage.delete(k),
    };
    globalThis.window = {
        location: { hash: '' },
        history: {
            replaceState: (_a, _b, hash) => {
                window.location.hash = hash;
            },
        },
        addEventListener() {},
        removeEventListener() {},
    };
    const react = {
        useState(initial) {
            const i = cursor++;
            if (!(i in state))
                state[i] = typeof initial === 'function' ? initial() : initial;
            return [
                state[i],
                (v) => {
                    state[i] = typeof v === 'function' ? v(state[i]) : v;
                },
            ];
        },
        useRef(initial) {
            const i = cursor++;
            return state[i] ?? (state[i] = { current: initial });
        },
        useCallback(fn) {
            return fn;
        },
        useEffect() {},
    };
    const source = ts.transpileModule(
        readFileSync(
            new URL(
                '../../resources/js/pages/lecture/use-presentation.ts',
                import.meta.url,
            ),
            'utf8',
        ),
        {
            compilerOptions: {
                module: ts.ModuleKind.CommonJS,
                target: ts.ScriptTarget.ES2022,
            },
        },
    ).outputText;
    const exports = {};
    new Function('require', 'exports', source)(
        (name) =>
            name === 'react'
                ? react
                : name === './presentation'
                  ? flow
                  : name === './scenes'
                    ? { scenes }
                    : null,
        exports,
    );
    const send = async (url, method, body) => {
        sent.push({ url, method, body });
        const result = await handler(url, method, body, room);
        if (result) room = result;
        return result;
    };
    return {
        sent,
        render() {
            cursor = 0;
            return exports.usePresentation(
                room,
                send,
                '/create',
                true,
                deckScenes,
                null,
            );
        },
    };
}
const baseRoom = {
    code: 'ABC123',
    manageUrl: '/manage',
    stateUrl: '/state',
    question: null,
    open: false,
    revealed: false,
    ended: false,
};
function successful(_url, _method, body, room) {
    if (_url === '/create') return { ...baseRoom, code: 'NEW234' };
    if (body.action === 'end') return { ...room, ended: true, open: false };
    return {
        ...(room ?? baseRoom),
        question: body.questionId ? { id: body.questionId } : null,
        open: body.phase === 'open',
        revealed: body.phase === 'results',
    };
}
test('four forward clicks from the cover open three questions then reveal only their combined portrait', async () => {
    const h = harness(null, successful);
    assert.equal(await h.render().start(), true);
    assert.equal(h.sent.filter((c) => c.url === '/create').length, 1);
    for (const questionId of [
        'profession',
        'savings_rate',
        'financial_level',
    ]) {
        await h.render().move(1);
        assert.equal(scenes[h.render().slide].poll, questionId);
        assert.equal(h.render().step, 0);
        assert.equal(h.sent.at(-1).body.questionId, questionId);
        assert.equal(h.sent.at(-1).body.phase, 'open');
    }
    await h.render().move(1);
    assert.equal(h.render().slide, portraitSlide);
    assert.equal(h.sent.at(-1).body.questionId, null);
    assert.equal(h.sent.at(-1).body.phase, 'portrait');
    assert.deepEqual(
        h.sent.filter((c) => c.body.questionId).map((c) => c.body.phase),
        ['open', 'open', 'open'],
    );
    await h.render().move(1);
    assert.equal(h.render().slide, firstMapSlide);
});
test('failed auto-open keeps the current scene and retries the identical command', async () => {
    let failOpen = true;
    const h = harness(baseRoom, async (u, m, b, r) =>
        b.phase === 'open' && failOpen ? null : successful(u, m, b, r),
    );
    await h.render().start();
    await h.render().move(1);
    assert.equal(h.render().slide, 0);
    assert.equal(h.render().retrying, true);
    const failed = h.sent.at(-1).body;
    failOpen = false;
    await h.render().move(1);
    assert.deepEqual(h.sent.at(-1).body, failed);
    assert.equal(h.render().slide, 1);
    assert.equal(h.render().step, 0);
});
test('combined portrait sends and retries one idempotent command even without an active room question', async () => {
    let failPortrait = true;
    const saved = JSON.stringify({
        code: baseRoom.code,
        position: { slide: portraitSlide - 1, step: 0 },
    });
    const h = harness(
        baseRoom,
        async (u, m, b, r) =>
            b.phase === 'portrait' && failPortrait
                ? null
                : successful(u, m, b, r),
        [['lecture-clicker-v4', saved]],
    );
    await h.render().move(1);
    assert.equal(h.render().slide, portraitSlide - 1);
    assert.equal(h.render().retrying, true);
    const failed = h.sent.at(-1).body;
    assert.equal(failed.questionId, null);
    assert.equal(failed.phase, 'portrait');
    assert.equal(typeof failed.commandId, 'string');
    failPortrait = false;
    await h.render().move(-1);
    assert.deepEqual(h.sent.at(-1).body, failed);
    assert.equal(h.render().slide, portraitSlide);
    assert.equal(h.render().retrying, false);
    await h.render().move(1);
    assert.equal(h.render().slide, firstMapSlide);
    assert.equal(h.sent.length, 2);
});
test('ordinary quiz transitions still wait for acknowledgement and retry without skipping phases', async () => {
    let failOpen = true;
    const saved = JSON.stringify({
        code: baseRoom.code,
        position: { slide: quizSlide, step: 0 },
    });
    const h = harness(
        { ...baseRoom, question: { id: 'exchange' } },
        async (u, m, b, r) =>
            b.phase === 'open' && failOpen ? null : successful(u, m, b, r),
        [['lecture-clicker-v4', saved]],
    );
    await h.render().move(1);
    assert.equal(h.render().step, 0);
    assert.equal(h.render().retrying, true);
    const failed = h.sent.at(-1).body;
    failOpen = false;
    await h.render().move(1);
    assert.deepEqual(h.sent.at(-1).body, failed);
    assert.equal(h.render().step, 1);
    await h.render().move(1);
    assert.equal(h.render().step, 2);
    assert.equal(h.sent.at(-1).body.phase, 'closed');
    await h.render().move(1);
    assert.equal(h.render().step, 3);
    assert.equal(h.sent.at(-1).body.phase, 'results');
    await h.render().move(1);
    assert.equal(h.render().slide, quizSlide + 1);
    assert.equal(h.sent.at(-1).body.questionId, null);
    assert.equal(h.sent.at(-1).body.phase, 'waiting');
});
test('repeated clicks while request is in flight cannot skip an audience question', async () => {
    let release;
    const h = harness(baseRoom, async (u, m, b, r) =>
        b.phase === 'open'
            ? await new Promise((resolve) => {
                  release = () => resolve(successful(u, m, b, r));
              })
            : successful(u, m, b, r),
    );
    await h.render().start();
    const first = h.render().move(1);
    await h.render().move(1);
    assert.equal(h.sent.filter((c) => c.body.phase === 'open').length, 1);
    assert.equal(h.render().slide, 0);
    release();
    await first;
    assert.equal(h.render().slide, 1);
    assert.equal(h.render().step, 0);
});
test('the final click ends the room and a new launch creates a fresh session', async () => {
    const h = harness(baseRoom, successful);
    await h.render().start();
    for (
        let i = 0;
        i <=
            scenes.reduce((total, scene) => total + flow.stepCount(scene), 0) &&
        !h.sent.some((c) => c.body.action === 'end');
        i++
    )
        await h.render().move(1);
    assert.equal(h.sent.filter((c) => c.body.action === 'end').length, 1);
    assert.equal(h.render().slide, scenes.length - 1);
    assert.equal(h.render().step, 1);
    await h.render().start();
    assert.equal(h.sent.filter((c) => c.url === '/create').length, 1);
    assert.equal(h.render().slide, 0);
    assert.equal(h.render().active, true);
    await h.render().move(1);
    assert.equal(h.render().slide, 1);
});

test('new portrait order ignores old stored positions and restores current-version runs', () => {
    const saved = JSON.stringify({
        code: baseRoom.code,
        position: { slide: firstMapSlide, step: 0 },
    });
    const legacy = harness(baseRoom, successful, [
        ['lecture-clicker-v3', saved],
    ]);
    assert.equal(legacy.render().active, false);
    assert.equal(legacy.render().slide, 0);
    const current = harness(baseRoom, successful, [
        ['lecture-clicker-v4', saved],
    ]);
    assert.equal(current.render().active, true);
    assert.equal(current.render().slide, firstMapSlide);
});

test('ecosystems lecture keeps the two-hour schedule, two polls and the interactive steps', () => {
    assert.equal(ecosystemsDuration, 120);
    assert.equal(ecosystemsScenes.length, 32);
    assert.equal(ecosystemsScenes[17].breakAfter, 5);
    assert.deepEqual(
        ecosystemsScenes.slice(3, 7).map((scene) => scene.kind),
        ['poll', 'card-payment', 'interbank-payment', 'content'],
    );

    let position = { slide: 3, step: 3 };

    for (const slide of [4, 5]) {
        for (let step = 0; step < 4; step++) {
            position = flow.movePosition(ecosystemsScenes, position, 1);
            assert.deepEqual(position, { slide, step });
        }
    }

    assert.deepEqual(flow.movePosition(ecosystemsScenes, position, 1), {
        slide: 6,
        step: 0,
    });
    assert.equal(
        ecosystemsScenes
            .filter((scene) => scene.block === 3)
            .reduce((time, scene) => time + scene.minutes, 0),
        33,
    );
    assert.deepEqual(
        ecosystemsScenes
            .filter((scene) => scene.poll)
            .map((scene) => scene.poll),
        ['ecosystems_card', 'ecosystems_future'],
    );
    const interactive = ecosystemsScenes.filter(
        (scene) => scene.body.layout === 'interactive',
    );
    assert.deepEqual(interactive.map(flow.stepCount), [4, 4, 4, 4, 3, 2]);
    for (const scene of ecosystemsScenes.filter((scene) => scene.recap)) {
        assert.ok(architectureScenes[scene.recap.slide - 1]);
    }
});

test('the closing poll advances through its phases before ending the room', async () => {
    const finalScene = ecosystemsScenes.at(-1);
    const h = harness(baseRoom, successful, [], [finalScene]);

    assert.equal(await h.render().start(), true);
    for (let step = 1; step <= 3; step++) {
        await h.render().move(1);
        assert.equal(h.render().step, step);
        assert.equal(h.sent.at(-1).body.phase, flow.pollPhases[step]);
    }

    assert.equal(flow.nextCue(finalScene, 3), 'Завершить лекцию');
    await h.render().move(1);
    assert.equal(h.sent.at(-1).body.action, 'end');
    assert.equal(h.render().step, 4);
    assert.equal(flow.nextCue(finalScene, 4), 'Лекция завершена');
});
