import { flushPromises, mount } from '@vue/test-utils';
import copy from 'copy-to-clipboard';
import { afterEach, expect, it, vi } from 'vite-plus/test';
import CopyClipboard from './CopyClipboard.vue';

vi.mock('copy-to-clipboard', () => ({ default: vi.fn() }));

afterEach(() => {
    vi.clearAllMocks();
    vi.useRealTimers();
});

it.each([
    ['plain text', 'plain text'],
    [{ message: 'hello' }, '{\n\t"message": "hello"\n}'],
])('copies %j and shows success while keeping keyboard focus', async (data, expected) => {
    vi.useFakeTimers();
    copy.mockResolvedValue(true);
    const wrapper = mount(CopyClipboard, {
        props: { data },
        slots: { default: '<pre>Content</pre>' },
        attachTo: document.body,
    });
    const button = wrapper.get('button');
    expect(button.attributes('type')).toBe('button');
    expect(button.attributes('aria-label')).toBe('Copy to clipboard');

    button.element.focus();
    await button.trigger('click');
    await flushPromises();

    expect(copy).toHaveBeenCalledWith(expected, { fallbackToPrompt: true });
    expect(wrapper.get('button').element).toBe(button.element);
    expect(button.attributes('aria-label')).toBe('Copied');
    expect(document.activeElement).toBe(button.element);
    expect(wrapper.find('pre').text()).toBe('Content');

    await vi.advanceTimersByTimeAsync(750);
    await button.trigger('click');
    await flushPromises();

    expect(copy).toHaveBeenCalledTimes(1);
    expect(button.attributes('aria-label')).toBe('Copied');

    await vi.advanceTimersByTimeAsync(250);

    expect(button.attributes('aria-label')).toBe('Copy to clipboard');
    expect(document.activeElement).toBe(button.element);
    wrapper.unmount();
});

it('does not show success when the clipboard requires manual copying', async () => {
    copy.mockResolvedValue(false);
    const wrapper = mount(CopyClipboard, { props: { data: 'text' } });
    await wrapper.get('button').trigger('click');
    await flushPromises();

    expect(copy).toHaveBeenCalledWith('text', { fallbackToPrompt: true });
    expect(wrapper.get('button').attributes('aria-label')).toBe('Copy to clipboard');
    wrapper.unmount();
});
