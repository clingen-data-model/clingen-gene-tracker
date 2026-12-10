const baseUrl = '/api/users'
const state = {
    items: []
}

const getters = {
    Items: function (state) {
        return state.items;
    },
    getCurators: (state) => {
        return state.items.filter(item => { 
            return item.expert_panels.filter(panel => panel.pivot.is_curator).length > 0
        })
    }
}

const mutations = {
    setItems: function (state, items) {
        state.items = items
    }
}

const actions = {
    getAllItems: function ( {commit} ) {
        return window.axios.get(baseUrl+'?with=roles,expertPanels')
            .then(function (response) {
                commit('setItems', response.data.data)
            })
            .catch(function (error) {
                console.error(error);
            })
    }
}

export default {
    namespaced: true,
    state,
    getters,
    actions,
    mutations
}
