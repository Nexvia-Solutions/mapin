export function shout(text) {
    return text.toUpperCase();
}

export const twice = (text) => shout(text) + shout(text);
