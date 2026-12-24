import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ReportSectionData from './ReportSectionData.vue';

function cells(domains: Record<string, unknown>[]): string[] {
    const wrapper = mount(ReportSectionData, { props: { sectionKey: 'domain_results', data: { domains } } });

    return wrapper.findAll('tbody tr').map((row) => row.findAll('td')[3].text());
}

describe('ReportSectionData — domain_results, «Sem resultado»', () => {
    it('says «n/d» when the count cannot be determined, never the «—» that means zero', () => {
        expect(
            cells([
                { label: 'Escrita', value: '70.0', placed: 6, succeeded: 5, students_without_result: null, coverage_unknown: true },
                { label: 'Leitura', value: '65.0', placed: 6, succeeded: 4, students_without_result: 0, coverage_unknown: false },
                { label: 'Oralidade', value: '60.0', placed: 4, succeeded: 3, students_without_result: 2 },
            ]),
        ).toEqual(['n/d', '—', '2']);
    });
});
