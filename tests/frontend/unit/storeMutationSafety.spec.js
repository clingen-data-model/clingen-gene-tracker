import { describe, expect, it } from 'vitest'
import { createStore } from 'vuex'
import workingGroups from '../../../resources/assets/js/store/modules/working_groups'

function makeStore(namespace, module) {
    return createStore({
        modules: {
            [namespace]: {
                ...module,
                state: () => ({ items: [] }),
            },
        },
    })
}

describe('working-group mutation index safety', () => {
    it('removes the requested existing item', () => {
        const store = makeStore('workingGroups', workingGroups)
        store.state.workingGroups.items.push({ id: 1 }, { id: 2 })

        store.commit('workingGroups/removeItem', 1)

        expect(store.state.workingGroups.items).toEqual([{ id: 2 }])
    })

    it('leaves all items intact when the requested item is missing', () => {
        const store = makeStore('workingGroups', workingGroups)
        store.state.workingGroups.items.push({ id: 1 }, { id: 2 })

        store.commit('workingGroups/removeItem', 999)

        expect(store.state.workingGroups.items).toEqual([{ id: 1 }, { id: 2 }])
    })
})
