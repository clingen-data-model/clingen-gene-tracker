import queryStringFromParams from '../../http/query_string_from_params'

const baseUrl = '/api/expert-panels'
const state = {
    items: []
}

const getters = {
    Items: function (state) {
        return state.items;
    }
}

const mutations = {
    setItems: function (state, items) {
        state.items = items
    }
}

const actions = {
    getAllItems: function ( {commit}, params ) {
        let url = baseUrl+queryStringFromParams(params);
        window.axios.get(url)
            .then(function (response) {
                commit('setItems', response.data)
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
