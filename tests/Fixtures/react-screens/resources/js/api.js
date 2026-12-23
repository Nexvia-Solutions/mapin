import axios from 'axios';

export async function savePlant(apiPrefix, plant) {
    const { data } = await axios.post(`${apiPrefix}/plants`, plant);
    return data;
}

export async function removePlant(apiPrefix, id) {
    await axios.delete(`${apiPrefix}/plants/${id}`);
}
