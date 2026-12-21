import 'dotenv/config';
import test, { before, after, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import request from 'supertest';
import mongoose from 'mongoose';
import { MongoMemoryServer } from 'mongodb-memory-server';
import bcrypt from 'bcryptjs';
import jwt from 'jsonwebtoken';
import { createApp } from '../src/app.js';
import User from '../src/models/User.js';
import Outage from '../src/models/Outage.js';

let mongo;
let app;
let visitor;
let desk;

before(async () => {
  process.env.JWT_SECRET = 'test-secret';
  mongo = await MongoMemoryServer.create();
  await mongoose.connect(mongo.getUri());
  app = createApp();
});

beforeEach(async () => {
  await Promise.all([User.deleteMany({}), Outage.deleteMany({})]);
  visitor = await User.create({
    name: 'Visitor One', email: 'visitor@example.com',
    passwordHash: await bcrypt.hash('visitor123', 4), role: 'visitor'
  });
  desk = await User.create({
    name: 'Desk User', email: 'desk@example.com',
    passwordHash: await bcrypt.hash('desk1234', 4), role: 'desk'
  });
});

after(async () => {
  await mongoose.disconnect();
  await mongo.stop();
});

function token(user) {
  return jwt.sign({ sub: user.id, role: user.role }, process.env.JWT_SECRET, { expiresIn: '1h' });
}

test('health and outage lookup endpoints return success', async () => {
  const health = await request(app).get('/api/health');
  assert.equal(health.status, 200);
  const lookups = await request(app).get('/api/outages/lookups');
  assert.equal(lookups.status, 200);
  assert.equal(lookups.body.zones.length, 5);
});

test('registers a visitor, hashes credentials, and authenticates login', async () => {
  const registered = await request(app).post('/api/auth/register')
    .send({ name: 'New Visitor', email: 'new@example.com', password: 'a-secure-pass' });
  assert.equal(registered.status, 201);
  assert.equal(registered.body.user.role, 'visitor');
  assert.ok(registered.body.token);
  const stored = await User.findOne({ email: 'new@example.com' }).select('+passwordHash');
  assert.notEqual(stored.passwordHash, 'a-secure-pass');

  const login = await request(app).post('/api/auth/login')
    .send({ email: 'new@example.com', password: 'a-secure-pass' });
  assert.equal(login.status, 200);
  const rejected = await request(app).post('/api/auth/login')
    .send({ email: 'new@example.com', password: 'wrong-password' });
  assert.equal(rejected.status, 401);

  const invalidEmail = await request(app).post('/api/auth/register')
    .send({ name: 'Other User', email: 'not-an-email', password: 'a-secure-pass' });
  assert.equal(invalidEmail.status, 422);
});

test('rejects missing or invalid outage input', async () => {
  const result = await request(app).post('/api/outages')
    .set('Authorization', `Bearer ${token(visitor)}`)
    .send({ zone: 'unknown', severity: 'bad', startedAt: 'bad' });
  assert.equal(result.status, 422);
  assert.equal(result.body.error.code, 'validation_failed');
});

test('searches and filters reports and returns summary', async () => {
  await Outage.create([
    { zone: 'north', zoneName: 'North Campus', reporterName: 'Visitor One', severity: 'partial',
      description: 'North campus outage affecting the library.', startedAt: new Date(Date.now() - 3600000),
      services: ['electricity'], createdBy: visitor._id },
    { zone: 'south', zoneName: 'South Campus', reporterName: 'Visitor One', severity: 'full',
      description: 'South campus outage affecting the residence.', startedAt: new Date(Date.now() - 7200000),
      services: ['internet'], createdBy: visitor._id }
  ]);
  const list = await request(app).get('/api/outages?zone=north&service=electricity&q=library');
  assert.equal(list.status, 200);
  assert.equal(list.body.meta.count, 1);
  assert.equal(list.body.data[0].zone, 'north');
  const summary = await request(app).get('/api/outages/summary');
  assert.equal(summary.body.active, 2);
});

test('authenticated visitor can create and edit an owned report', async () => {
  const created = await request(app).post('/api/outages')
    .set('Authorization', `Bearer ${token(visitor)}`)
    .send({
      zone: 'north', reporterName: 'Visitor One', severity: 'partial',
      description: 'Power is out across the north block.',
      startedAt: new Date(Date.now() - 3600000).toISOString(), services: ['electricity']
    });
  assert.equal(created.status, 201);
  const updated = await request(app).put(`/api/outages/${created.body.data._id}`)
    .set('Authorization', `Bearer ${token(visitor)}`)
    .send({ description: 'Updated description for the north block outage.' });
  assert.equal(updated.status, 200);
  assert.match(updated.body.data.description, /Updated description/);
});

test('rejects duplicate reports and enforces confirmation ownership', async () => {
  const other = await User.create({
    name: 'Other Visitor', email: 'other@example.com',
    passwordHash: await bcrypt.hash('other1234', 4), role: 'visitor'
  });
  const startedAt = new Date(Date.now() - 3600000);
  const created = await request(app).post('/api/outages')
    .set('Authorization', `Bearer ${token(visitor)}`)
    .send({ zone: 'north', reporterName: 'Visitor One', severity: 'partial',
      description: 'A power outage in the north zone.', startedAt: startedAt.toISOString() });
  assert.equal(created.status, 201);
  const duplicate = await request(app).post('/api/outages')
    .set('Authorization', `Bearer ${token(visitor)}`)
    .send({ zone: 'north', reporterName: 'Visitor One', severity: 'partial',
      description: 'A second report for the same north zone.', startedAt: startedAt.toISOString() });
  assert.equal(duplicate.status, 409);

  const firstConfirm = await request(app).post(`/api/outages/${created.body.data._id}/confirm`)
    .set('Authorization', `Bearer ${token(other)}`).send({});
  assert.equal(firstConfirm.status, 200);
  const repeated = await request(app).post(`/api/outages/${created.body.data._id}/confirm`)
    .set('Authorization', `Bearer ${token(other)}`).send({});
  assert.equal(repeated.status, 409);
  const thirdUser = await User.create({
    name: 'Third Visitor', email: 'third@example.com',
    passwordHash: await bcrypt.hash('third1234', 4), role: 'visitor'
  });
  const verified = await request(app).post(`/api/outages/${created.body.data._id}/confirm`)
    .set('Authorization', `Bearer ${token(thirdUser)}`).send({});
  assert.equal(verified.body.data.status, 'verified');
});

test('unauthenticated create and unauthorized edit are rejected', async () => {
  const create = await request(app).post('/api/outages').send({ zone: 'north' });
  assert.equal(create.status, 401);

  const other = await User.create({
    name: 'Other Visitor', email: 'other@example.com',
    passwordHash: await bcrypt.hash('other1234', 4), role: 'visitor'
  });
  const outage = await Outage.create({
    zone: 'south', zoneName: 'South Campus', reporterName: 'Visitor One',
    severity: 'full', description: 'A complete outage in south campus.',
    startedAt: new Date(Date.now() - 3600000), createdBy: visitor._id
  });
  const edit = await request(app).put(`/api/outages/${outage.id}`)
    .set('Authorization', `Bearer ${token(other)}`)
    .send({ description: 'I should not be able to edit this.' });
  assert.equal(edit.status, 403);
});

test('owner can delete, and other visitors cannot', async () => {
  const other = await User.create({
    name: 'Other Visitor', email: 'other@example.com',
    passwordHash: await bcrypt.hash('other1234', 4), role: 'visitor'
  });
  const outage = await Outage.create({
    zone: 'south', zoneName: 'South Campus', reporterName: 'Visitor One',
    severity: 'full', description: 'A complete outage in south campus.',
    startedAt: new Date(Date.now() - 3600000), createdBy: visitor._id
  });
  const denied = await request(app).delete(`/api/outages/${outage.id}`)
    .set('Authorization', `Bearer ${token(other)}`);
  assert.equal(denied.status, 403);
  const removed = await request(app).delete(`/api/outages/${outage.id}`)
    .set('Authorization', `Bearer ${token(visitor)}`);
  assert.equal(removed.status, 204);
  assert.equal(await Outage.findById(outage.id), null);
});

test('desk role can update status but visitor cannot', async () => {
  const outage = await Outage.create({
    zone: 'west', zoneName: 'West Campus', reporterName: 'Visitor One',
    severity: 'partial', description: 'An outage affecting the west campus.',
    startedAt: new Date(Date.now() - 3600000), createdBy: visitor._id
  });
  const denied = await request(app).post(`/api/outages/${outage.id}/updates`)
    .set('Authorization', `Bearer ${token(visitor)}`)
    .send({ status: 'crew', note: 'Crew on site.' });
  assert.equal(denied.status, 403);

  const allowed = await request(app).post(`/api/outages/${outage.id}/updates`)
    .set('Authorization', `Bearer ${token(desk)}`)
    .send({ status: 'crew', note: 'Crew on site.' });
  assert.equal(allowed.status, 200);
  assert.equal(allowed.body.data.status, 'crew');
  const backwards = await request(app).post(`/api/outages/${outage.id}/updates`)
    .set('Authorization', `Bearer ${token(desk)}`)
    .send({ status: 'verified', note: 'This is a backwards update.' });
  assert.equal(backwards.status, 422);
});

test('authenticated users can save zone subscriptions', async () => {
  const unauthorized = await request(app).get('/api/subscriptions');
  assert.equal(unauthorized.status, 401);
  const saved = await request(app).put('/api/subscriptions')
    .set('Authorization', `Bearer ${token(visitor)}`)
    .send({ zones: ['north', 'central', 'invalid', 'north'] });
  assert.equal(saved.status, 200);
  assert.deepEqual(saved.body.data.sort(), ['central', 'north']);
  const loaded = await request(app).get('/api/subscriptions')
    .set('Authorization', `Bearer ${token(visitor)}`);
  assert.deepEqual(loaded.body.data.sort(), ['central', 'north']);
});
