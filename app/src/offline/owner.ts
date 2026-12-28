/**
 * L206: the offline store belongs to one person. Personal items (cached reports and drafts, My Forms, the
 * stored `/me`, the send queue) live under the user's id; form definitions, translations and settings are
 * shared. Whoever is signed in is the owner of what is read and written.
 */
let owner: number | null = null;

export const setOwner = (userId: number | null): void => {
  owner = userId;
};

export const getOwner = (): number | null => owner;

export const userPrefix = (userId: number): string => `offline:u${userId}:`;

export const userKey = (userId: number, rest: string): string => `${userPrefix(userId)}${rest}`;

/** The signed-in person's key, or null with nobody signed in (nothing is read or written then). */
export const ownKey = (rest: string): string | null => (owner === null ? null : userKey(owner, rest));
