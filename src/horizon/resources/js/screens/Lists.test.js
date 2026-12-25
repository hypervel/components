import { flushPromises, mount, shallowMount } from '@vue/test-utils';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';
import { createMemoryHistory, createRouter, RouterView } from 'vue-router';
import Base from '../base';
import Poll from '../components/Poll.vue';
import RecentJobs from './recentJobs/index.vue';
import FailedJobs from './failedJobs/index.vue';
import MonitoredJobs from './monitoring/tag-jobs.vue';
import Batches from './batches/index.vue';

let wrapper;
const http = { get: vi.fn() };

function response(key, prefix) {
    return {
        data: {
            [key]: Array.from({ length: 50 }, (_, index) => ({
                id: `${prefix}-${index}`,
                name: prefix,
                payload: {},
                retried_by: [],
                createdAt: '2026-01-01',
            })),
            total: 100,
            next_before_id: `${prefix}-49`,
        },
    };
}

function mountList(component) {
    wrapper = shallowMount(component, {
        props: component === MonitoredJobs ? { type: 'jobs' } : {},
        global: {
            components: { poll: Poll },
            stubs: { poll: false, 'router-link': true },
            mixins: [Base, { data: () => ({ autoLoadsNewEntries: true }) }],
            mocks: { $http: http, $route: { params: { type: 'pending', tag: 'example' } } },
        },
    });
}

async function mountBatches(query = {}) {
    const batchRouter = createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/batches', name: 'batches', component: Batches }],
    });
    await batchRouter.push({ name: 'batches', query });
    wrapper = mount(RouterView, {
        global: {
            plugins: [batchRouter],
            components: { poll: Poll },
            stubs: { 'router-link': true },
            mixins: [Base, { data: () => ({ autoLoadsNewEntries: true }) }],
            mocks: { $http: http },
        },
    });
    return batchRouter;
}

beforeEach(() => {
    vi.useFakeTimers();
    vi.stubGlobal('Horizon', { basePath: '/horizon' });
    vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
    http.get.mockReset();
});

afterEach(() => {
    wrapper?.unmount();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
    vi.useRealTimers();
});

it.each([
    ['recent jobs', RecentJobs, 'jobs'],
    ['failed jobs', FailedJobs, 'jobs'],
    ['monitored jobs', MonitoredJobs, 'jobs'],
    ['batches', Batches, 'batches'],
])('%s waits for slow loads and ignores a superseded refresh', async (_, component, key) => {
    const initial = Promise.withResolvers();
    http.get.mockReturnValue(initial.promise);
    if (component === Batches) await mountBatches();
    else mountList(component);
    const list = wrapper.findComponent(component);
    expect(http.get).toHaveBeenCalledTimes(1);
    await vi.advanceTimersByTimeAsync(3000);
    expect(http.get).toHaveBeenCalledTimes(1);
    initial.resolve(response(key, 'initial'));
    await flushPromises();

    const old = Promise.withResolvers();
    const current = Promise.withResolvers();
    http.get.mockReturnValueOnce(old.promise).mockReturnValueOnce(current.promise);
    await vi.advanceTimersByTimeAsync(3000);
    const signal = http.get.mock.calls[1][1].signal;
    await wrapper.findAll('button').at(-1).trigger('click');
    await flushPromises();
    expect(signal.aborted).toBe(true);
    expect(http.get).toHaveBeenCalledTimes(3);
    await vi.advanceTimersByTimeAsync(3000);
    expect(http.get).toHaveBeenCalledTimes(3);

    current.resolve(response(key, 'current'));
    await flushPromises();
    old.resolve(response(key, 'stale'));
    await flushPromises();
    expect(list.vm[key][0].id).toBe('current-0');

    const leaving = Promise.withResolvers();
    http.get.mockReturnValueOnce(leaving.promise);
    list.vm.loadNewEntries();
    const leavingSignal = http.get.mock.calls.at(-1)[1].signal;
    wrapper.unmount();
    wrapper = null;
    expect(leavingSignal.aborted).toBe(true);
    leaving.reject(new Error('canceled'));
    await flushPromises();
});

it('shows the newest retry status in the failed job tooltip', async () => {
    const page = response('jobs', 'failed');
    page.data.jobs[0].retried_by = [{ status: 'completed' }, { status: 'failed' }];
    http.get.mockResolvedValue(page);
    mountList(FailedJobs);
    await flushPromises();

    expect(wrapper.get('small[title]').attributes('title')).toBe('Total retries: 2, Last retry status: Completed');
});

it('keeps failed-job cursors consistent on the first page, next page and refresh', async () => {
    http.get.mockResolvedValue(response('jobs', 'job'));
    mountList(FailedJobs);
    await flushPromises();
    expect(http.get.mock.calls[0][1].params.starting_at).toBe(-1);
    await wrapper.findAll('button').at(-1).trigger('click');
    await flushPromises();
    expect(http.get.mock.calls[1][1].params.starting_at).toBe(49);
    await vi.advanceTimersByTimeAsync(3000);
    expect(http.get.mock.calls[2][1].params.starting_at).toBe(49);
});

it('searches failed tags once from page one and cancels a queued search when leaving', async () => {
    http.get.mockResolvedValue(response('jobs', 'job'));
    mountList(FailedJobs);
    await flushPromises();
    await wrapper.findAll('button').at(-1).trigger('click');
    await flushPromises();
    http.get.mockClear();
    await wrapper.find('input').setValue('queue:a+b&c#d');
    await vi.advanceTimersByTimeAsync(500);
    expect(http.get).toHaveBeenCalledTimes(1);
    expect(http.get.mock.calls[0][1].params).toEqual({ tag: 'queue:a+b&c#d', starting_at: -1 });
    expect(wrapper.vm.page).toBe(1);
    await wrapper.find('input').setValue('abandoned');
    wrapper.unmount();
    wrapper = null;
    await vi.advanceTimersByTimeAsync(500);
    expect(http.get).toHaveBeenCalledTimes(1);
});

it('does not write batch search parameters onto the next screen after leaving', async () => {
    http.get.mockResolvedValue(response('batches', 'batch'));
    const batchRouter = await mountBatches();
    await flushPromises();
    await wrapper.find('input').setValue('abandoned');
    wrapper.unmount();
    wrapper = null;
    await vi.advanceTimersByTimeAsync(500);
    expect(batchRouter.currentRoute.value.query).toEqual({});
    expect(http.get).toHaveBeenCalledTimes(1);
});

it('navigates through an empty batch search page and back to each previous cursor', async () => {
    const cursors = [undefined, 'one', 'two', 'three'];
    http.get.mockImplementation((_url, { params }) => {
        const page = cursors.indexOf(params.before_id);
        const result = response('batches', String(page));
        result.data.next_before_id = cursors[page + 1] ?? null;
        if (page === 2) result.data.batches = [];
        return Promise.resolve(result);
    });
    const batchRouter = await mountBatches({ query: 'imports' });
    await flushPromises();
    for (const [button, page] of [
        [1, 1],
        [1, 2],
        [1, 3],
        [0, 2],
        [0, 1],
    ]) {
        await wrapper.findAll('button')[button].trigger('click');
        await flushPromises();
        expect(batchRouter.currentRoute.value.query.before_id).toBe(cursors[page]);
        expect(wrapper.find('tbody').exists()).toBe(page !== 2);
        expect(wrapper.findComponent(Batches).vm.batches[0]?.id).toBe(page === 2 ? undefined : `${page}-0`);
    }

    await wrapper.find('input').setValue('exports');
    await vi.advanceTimersByTimeAsync(500);
    await flushPromises();
    expect(batchRouter.currentRoute.value.query).toEqual({ query: 'exports' });
    batchRouter.back();
    await flushPromises();
    await vi.advanceTimersByTimeAsync(500);
    expect(wrapper.find('input').element.value).toBe('imports');
    expect(http.get.mock.calls.map(([, { params }]) => [params.query, params.before_id])).toEqual([
        ['imports', undefined],
        ['imports', 'one'],
        ['imports', 'two'],
        ['imports', 'three'],
        ['imports', 'two'],
        ['imports', 'one'],
        ['exports', undefined],
        ['imports', 'one'],
    ]);
});

it('offers the first page when a batch search is opened directly at a cursor', async () => {
    http.get.mockImplementation((_url, { params }) =>
        Promise.resolve({ data: { batches: [], next_before_id: params.before_id ? null : '0' } }),
    );
    const batchRouter = await mountBatches({ query: 'imports', before_id: '0' });
    await flushPromises();
    const [first, next] = wrapper.findAll('button');
    expect(first.text()).toBe('First page');
    expect(next.element.disabled).toBe(true);
    await first.trigger('click');
    await flushPromises();
    expect(batchRouter.currentRoute.value.query).toEqual({ query: 'imports' });
    await wrapper.findAll('button')[1].trigger('click');
    await flushPromises();
    expect(wrapper.find('button').text()).toBe('Previous');
    batchRouter.go(-2);
    await flushPromises();
    expect(wrapper.find('button').text()).toBe('First page');
});
