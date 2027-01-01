# Changelog

## Unreleased

- **Boost to a temperature** (changed): a boost is now the temperature you want for a while, no longer a number of
  degrees added to the schedule. It can therefore heat (or cool) a room that is off, and the temperature does not move
  when the slot changes or when the room is vacant. The API takes `target` instead of `delta`. Boosts running during the
  update are ended.
- **Boost before coming home**: a boost started while the house is empty or during a vacation now runs until its end.
  Once somebody is home, it stops as before if everybody leaves again.
- **Turn a room off for a while**: a new button on the room card keeps a room off for a duration or until a time, for
  example when a fire is lit.
- **Stop signals**: each room can have sensors or switches that keep it off as long as they are active.

## 0.7.0

- **Overview, boost**: a running boost (or manual change) now has its own highlighted strip on the room card, with its
  end, the time left and a button to cancel it. It says so when the boost has no effect for now (open window, slot
  that is off...).
- **Overview, explanations**: the room card shows whether somebody is detected, and explains why a room stays off: a
  schedule slot whose preset is off (presence does not restart it), a device switched off by hand, a presence not yet
  long enough for the *minimum presence*, a command held back by the anti-cycling protection and until when.
- **Overview, latest decisions**: the list follows the changes without reloading the page.
- **Language per notification destination**: each enabled destination of the *Notifications* page can have its own
  language, buttons included. By default it follows the *Language of notifications and history* setting, as before.

## 0.6.0

- **Minimum presence**: a new optional delay per room (in *Delays and reactions*). A room set back because it is
  vacant only reacts to a presence that lasts at least that long, so walking through it no longer starts the
  heating or cooling. The default, 0, reacts at once as before.
- **Boost when the room empties**: a new setting per room (in *Delays and reactions*) chooses what happens to a boost
  when everybody leaves the room: it goes on (as before, the default), it ends, or a notification asks, with a button
  to keep the boost and one to go back to the schedule (Home Assistant mobile app required).

## 0.5.1

- **Fix**: the add-on no longer fails to start after upgrading to 0.5.0. The migration that switches off the presets
  without a temperature stopped with "FOREIGN KEY constraint failed", because it stored the room and preset ids in
  a format that did not match the existing ones. A database that hit the error was left unchanged and is migrated on
  the next start.

## 0.5.0

- **A preset can be off in a room**: in the room editor, each preset has an **Off** box next to its heating and
  cooling temperature. A preset that is off switches the room off while it applies (schedule slot, vacancy,
  vacation, empty house), and no pre-heating anticipates it.
- Every preset now needs a temperature or **Off** in each mode the room's devices can run in; the editor only
  shows those modes. Before, a missing temperature was accepted, then the engine could not evaluate the room,
  which silently disappeared from the overview and was no longer driven.
- **Migration**: every preset that had no temperature in a mode the room's devices can run in becomes **Off**.
  A preset created later starts **Off** in every room, and so do the missing ones of a restored backup.
- **History**: every automatic action (decision change, command sent, failed or postponed) now says why it happened
  and what triggered it, e.g. "Heating set to 17 °C. Reason: Night schedule until 22:30. Trigger: schedule slot
  change." Triggers include presence detected or gone, a window opened or closed, a person leaving or coming home,
  a temperature reading, the end of a waiting delay, a configuration change and a restart.

## 0.4.0

- **House empty**: a new setting chooses what happens once nobody has been home for the delay: everything off
  (as before, the default) or the **away preset**. With the away preset a room already off, or already more
  economical (an open window, a lower manual setting), stays as it is.
- Backups carry `offWhenHouseEmpty`; older backups are restored with everything off, as before.

## 0.3.0

- Rooms now have a list of **presence signals** instead of a single presence sensor: a signal is an entity that
  is *active* (motion sensor, light, switch, fan, media player that is on), a numeric sensor *above* a threshold
  (a power sensor) or a sensor *equal* to a value (Bermuda / ESPresense). A room is occupied while one of its
  signals is active, and vacant since the last one stopped being active otherwise (a power sensor wobbling in
  standby does not restart the vacancy delay).
- Unavailable or unknown signals are ignored, and no longer raise an unavailability alert nor take the room out
  of control. A room whose signals are all ignored is not considered vacant.
- **Migration**: the presence sensor of an existing room becomes one *active* signal (same behaviour as before).
- Backups are version 3 (`presenceSignals`); version 1 and 2 backups, with a `presenceSensor`, are still restored.
- Room editor: a new **searchable entity picker** (friendly name, entity id, area, live state, grouped by kind),
  shown as a bottom sheet on phones, for presence signals, windows and doors, devices and the temperature
  sensor. It starts with the room's area and falls back to the other areas when nothing matches.
- Room editor on phones: presence signals, openings and devices are stacked cards, with no horizontal scrolling.
- Discovery lists `activitySources` (lights, switches, fans, media players, power and room sensors) with the
  kind to use by default.

## 0.2.1

- Overview: the top row (HA Climate switch, season, presence, weather, vacation) fits on one line on a computer,
  with shorter texts; the link to the full history is gone (the History tab stays).
- Room cards show the **active setting** of the devices as Home Assistant reports it ("Active setting: Heat
  20.0 °C"), also while HA Climate is paused.
- A device that does not report `hvac_action` but is in an active HVAC mode is shown as "On" (it used to show
  "Idle") and counts in the "x of y heating" summary.
- Room editor: a help bubble next to "Windows and doors" lists the supported sensor types (a sensor without a
  device class, such as a group, is not listed: set "Show as" in Home Assistant).

## 0.2.0

- Behaviour change: the season is now **Winter or Summer** only. The old "Off" position is replaced by a separate
  **"HA Climate active / paused"** switch (Overview and Settings).
- While paused, HA Climate **controls nothing**: no command on your heaters or air conditioners, no notification,
  no Home Assistant persistent notification, no anti-cycling postponement, and a manual change on a device is no
  longer turned into an override (you are in charge). Boosts are refused (409 `paused`).
- While paused it keeps **observing and deciding** (rules, timers, alerts shown in the interface) and the history
  keeps running: every decision change is logged as what HA Climate *would* have done, marked as not applied
  ("Paused: HA Climate would have turned the heating off (nobody home). Nothing was sent.").
  Room cards show a "Simulation" chip.
- Pausing and resuming are recorded in the history (with the Home Assistant user). Pausing dismisses the persistent
  notifications HA Climate created; resuming evaluates every room at once (commands are sent, anti-cycling
  applies) and sends the notifications held back for alerts opened while paused.
- New `PUT /api/pause` endpoint; `paused` in the settings, the overview and the room statuses.
- Backups are version 2 (they carry `paused`); version 1 backups are still restored (season "off" becomes winter,
  paused).
- **Migration**: an installation whose season was "Off" becomes **Winter + paused** (nothing starts controlling
  your devices by surprise: switch HA Climate on when you are ready). Any other installation is unchanged and
  active. Going back to 0.1.x turns a paused installation into season "Off".

## 0.1.2

- Fix: the Schedules page stayed on "Loading…" when no schedule existed; it now offers to create the first one
  (and says so when a schedule link points to a deleted schedule).
- Fix: long notification service names were squeezed letter by letter in the Notifications targets list.

## 0.1.1

- Fix: the live room updates were cut every ~15 seconds behind the Home Assistant ingress (the heartbeat was
  slower than the internal server's idle timeout); it is now sent every 10 seconds.
- Quieter logs: the internal web-to-engine calls are only logged when something goes wrong.

## 0.1.0

- First release: room-by-room heating and air-conditioning scheduler with weekly schedules, presets, pre-heating,
  window, presence and vacation handling, manual overrides and boosts, anti short-cycling, alerts and history.
- Ingress web interface (English and French, light and dark).
