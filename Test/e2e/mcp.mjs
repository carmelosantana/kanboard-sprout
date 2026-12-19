// The Sprout tools against the garden and plant pages. Started by mcp.sh.
import assert from 'node:assert/strict';
import {call, checkTools, denied, seed, web} from './mcp-client.mjs';

const project_id = seed.project;
const read = (as, action, args) => call(as, 'sprout_read', action, args);
const write = (as, action, args) => call(as, 'sprout_write', action, args);
const fern = {project_id, name: 'Fern & friends', room: 'Hall', water_every: 7, feed_every: 30, notes: 'Likes shade'};
await checkTools('sprout', 'add', fern);

const added = await write('member', 'add', {...fern, request_key: 'fern'});
const plant_id = added.item.id;
const today = new Intl.DateTimeFormat('en-CA', {timeZone: 'America/New_York'}).format();
assert.deepEqual([added.zone, added.today, added.item.water.due_day, added.item.water.seen], ['America/New_York', today, today, 0]);
assert.deepEqual(await write('member', 'add', {...fern, request_key: 'fern'}), added);
const due = await read('reader', 'due', {project_id});
assert.deepEqual(due.items.map(({id, notes}) => [id, notes]), [[plant_id, undefined]]);

const open = await web('member');
const garden = view => open({controller: 'SproutController', action: 'index', plugin: 'Sprout', project_id, ...view});
const page = () => open({controller: 'SproutController', action: 'plant', plugin: 'Sprout', project_id, plant_id});
assert.match(await garden(), /1 plant needs care.*Needs care Hall Fern & friends Water today/);
const watered = await write('member', 'log_care', {plant_id, kind: 'water', seen: 0});
const care_id = watered.care_id;
assert.deepEqual([watered.item.water.last_day, watered.item.water.last_by.name, watered.item.water.seen], [today, 'member', care_id]);
assert.deepEqual(await write('member', 'log_care', {plant_id, kind: 'water', seen: 0}), watered);
assert.deepEqual((await read('reader', 'due', {project_id})).items, []);
assert.deepEqual((await read('reader', 'due', {project_id, days_ahead: 7})).items.map(({id}) => id), [plant_id]);
assert.match(await garden(), /Coming up.*Fern & friends/);
assert.match((await write('manager', 'log_care', {plant_id, kind: 'water', seen: 0})).error, /member already watered Fern & friends today at/);
assert.deepEqual(await write('manager', 'undo_care', {plant_id, care_id}), denied);
assert.deepEqual((await read('viewer', 'get', {plant_id})).items.map(({id, kind, day, user}) => [id, kind, day, user.name]), [[care_id, 'water', today, 'member']]);
const undone = await write('member', 'undo_care', {plant_id, care_id});
assert.deepEqual([undone.item.water.last_day, undone.item.water.due_day], [null, today]);
const back = await write('manager', 'log_care', {plant_id, kind: 'water', seen: 0, day: new Date(Date.parse(today) - 864e5).toISOString().slice(0, 10)});
assert.ok(back.care_id > 0);
assert.match((await write('member', 'log_care', {plant_id, kind: 'water', seen: 0})).error, /manager watered Fern & friends yesterday/);
console.log('PASS add once, log once, undo, refuse care the caller has not seen; the garden page moves the plant');

const updated = await write('member', 'update', {plant_id, revision: 1, room: 'Attic', feed_every: 0, carer_id: seed.users.manager.id});
assert.deepEqual([updated.item.name, updated.item.room, updated.item.feed, updated.item.carer.name], [fern.name, 'Attic', null, 'manager']);
assert.match((await write('member', 'update', {plant_id, revision: 1, name: 'Late'})).error, /changed since that revision/);
assert.match((await write('member', 'update', {plant_id, revision: 2, carer_id: seed.users.viewer.id})).error, /^carer_id: Choose someone/);
const text = await page();
assert.ok(text.includes('Attic') && text.includes('Likes shade'));
assert.equal((await write('member', 'archive', {plant_id})).item.archived, true);
assert.deepEqual([(await read('member', 'list', {project_id})).items, (await read('member', 'list', {project_id, archived: true})).items.length], [[], 1]);
assert.ok((await garden({view: 'archived'})).includes(fern.name));
const restored = await write('member', 'restore', {plant_id});
assert.equal(restored.item.archived, false);
console.log('PASS update, archive and restore; the plant and garden pages show the same');

const revision = restored.item.revision;
const rules = {add: fern, update: {plant_id, revision, name: 'x'}, log_care: {plant_id, kind: 'water', seen: back.care_id}, undo_care: {plant_id, care_id: back.care_id},
    archive: {plant_id}, restore: {plant_id}};
for (const as of ['viewer', 'stranger', 'boss']) {
    for (const [action, args] of Object.entries(rules)) assert.deepEqual(await write(as, action, args), denied, as + ' ' + action);
}
for (const as of ['stranger', 'boss']) {
    for (const [action, args] of Object.entries({due: {project_id}, list: {project_id}, get: {plant_id}})) assert.deepEqual(await read(as, action, args), denied, as + ' ' + action);
}
assert.deepEqual(await read('member', 'get', {plant_id: 99999}), denied);
assert.deepEqual((await read('member', 'get', {plant_id})).item, restored.item);
console.log('PASS a viewer cannot write, a stranger and an app admin are denied, refused calls change nothing');
