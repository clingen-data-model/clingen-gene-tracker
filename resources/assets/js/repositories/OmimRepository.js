import BaseRepo from './Repository.js'

var OmimRepo = Object.create(BaseRepo);
OmimRepo.baseUrl = '/api/omim';
OmimRepo.all = function (params) {
    throw ('"all" method is not supported');
};
OmimRepo.store = function (params) {
    throw ('"store" method is not supported');
};
OmimRepo.update = function (params) {
    throw ('"update" method is not supported');
};
OmimRepo.destroy = function (params) {
    throw ('"destroy" method is not supported');
};

OmimRepo.forCuration = function (curationId) {
    const url = `${OmimRepo.baseUrl}/curation/${curationId}`
    console.log({baseUrl: OmimRepo.baseUrl, curationId, url})
    return this.makeRequest('get', url)
}

export default OmimRepo
