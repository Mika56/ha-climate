# HA Climate

HA Climate drives the heating and air-conditioning devices of your Home Assistant installation **room by
room**. You describe each room (temperature sensor, presence signals, windows, climate devices), give it a weekly
schedule, and the add-on continuously decides, for every room, whether to heat, cool or stay off, and at which
target temperature. It talks to Home Assistant only (through the Supervisor); it makes **no external call**.

## Installation

1. In Home Assistant, open **Settings > Add-ons > Add-on store**.
2. Open the menu (three dots, top right) > **Repositories** and add the repository URL:
   `https://github.com/Mika56/ha-climate`
3. Install **HA Climate**, then **Start** it. Enable **Show in sidebar** to get the **Climate** panel.
4. Open the panel (or **Open Web UI**): the interface is served through Home Assistant's ingress, so it uses
   your Home Assistant login and needs no extra port or password.

The add-on is currently flagged *experimental*.

## Add-on options

| Option      | Default | Description                                                                         |
| ----------- | ------- | ----------------------------------------------------------------------------------- |
| `log_level` | `info`  | Verbosity of the add-on log (`trace`, `debug`, `info`, `notice`, `warning`, `error`, `fatal`). |

Everything else is configured in the add-on's own interface. Restart the add-on after changing the log level.

## First configuration walkthrough

1. **Settings**: choose the current **season** (winter = heating, summer = cooling), check that HA Climate is
   **active** (see [Pause](#pause)), review the presets (comfort, eco, night, away...) and the notification options.
2. **Schedules**: create a weekly schedule. A slot starts at a fixed time or relative to a Home Assistant entity
   (for example "bedtime"), and applies a preset.
3. **Rooms**: add a room, pick its temperature sensor, optional presence signals (see [Presence signals](#presence-signals)), window/door contacts and its
   climate devices (heating, cooling or reversible), set the temperature of each preset, then assign the schedule.
   Every preset needs a temperature, or **Off**, in each mode the devices can run in (heating when a device heats
   or is reversible, cooling when one cools or is reversible). A preset that is **Off** switches the room off while
   it applies: when the schedule is on it, when the room is vacant (eco), during a vacation or when the house is
   empty (away). No pre-heating happens ahead of a slot whose preset is off. A new preset starts **Off** in every
   room until you give it a temperature.
4. **Overview**: each room shows its current temperature, what the engine decided and *why* (the reason is always
   displayed). You can boost a room (choose its temperature for a while) or [turn it off for a while](#turning-a-room-off-for-a-while) from there.

## How decisions are made

For every room the engine evaluates a list of rules, **highest priority first; the first rule that has an opinion
wins**, and its reason is shown in the interface:

| Priority | Rule                    | Meaning                                                                |
| -------: | ----------------------- | ---------------------------------------------------------------------- |
|      900 | No device for the mode  | The room has no device able to heat (or cool) in the current mode.     |
|      850 | Stop                    | The room was turned off for a while, or one of its stop signals is active. |
|      800 | Vacation                | A vacation period is active: the away preset applies.                  |
|      700 | House empty             | Nobody is home (all tracked persons away long enough): everything off, or the away preset (setting). |
|      600 | Opening                 | A window or door has been open longer than the cut delay: devices off. |
|      500 | Override                | A manual change or boost is in force.                                  |
|      400 | Room vacancy            | The room has been empty longer than its vacancy delay.                 |
|     -900 | Pre-heating             | A warmer slot is coming: start early enough to reach it on time.       |
|    -1000 | Schedule                | The slot currently in force in the room's weekly schedule.             |

A **boost** sets the temperature of a room for a while, whatever its schedule. The overview suggests one: a bit more than
the current target, and at least the comfort of the room. It is an explicit request, so it wins over what would hold the
room back:

- a slot whose preset is **Off**: the boost switches the room on;
- a change of slot and pre-heating: the temperature stays the one you chose until the end of the boost;
- a **vacant room** (see [Leaving a room during a boost](#leaving-a-room-during-a-boost));
- an **empty house** or a **vacation**, when the boost is started during the absence, to prepare your return at an
  unusual time. Once somebody is home it is a boost like any other: if everybody leaves again, the *house empty* rule
  stops it after its delay. A boost started **before** everybody left is stopped in the same way.

An open window and a stop still beat a boost.

Devices are protected against short cycling (minimum on/off times) and use a hysteresis around the target. If a
temperature sensor or device becomes unavailable, the room is removed from control and an alert is raised
(including a Home Assistant persistent notification). Presence signals are not part of this: an unavailable
signal is simply ignored.

Every automatic action recorded in the **History** (decision change, command sent, failed or postponed) says why
it happened and what triggered it: the **reason** (the rule above that won, e.g. "Comfort schedule until 22:30",
"room empty since 07:30") and the **trigger** of the evaluation (schedule slot change, presence detected or gone,
window opened or closed, a person leaving or coming home, a new temperature reading, the end of a waiting delay,
a configuration change, a restart...).

## Presence signals

A room can have up to 20 **presence signals**: entities that tell that somebody is in the room. The room is
**occupied** while one of its signals is active, and **vacant** once none is, from the most recent change of
its signals; the *room vacancy* rule then applies after the vacancy delay. Three kinds exist:

| Kind    | Active while...                                            | Typical entity                                         |
| ------- | ---------------------------------------------------------- | ------------------------------------------------------ |
| Active  | the entity is `on` (`playing` or `paused` for a player)    | motion sensor, light, switch, fan, media player        |
| Above   | the numeric state is strictly above a threshold            | a power sensor (W): TV, computer, console              |
| Equals  | the state is exactly a given value                         | a Bermuda / ESPresense room sensor (value = the room)  |

Good to know:

- A signal whose entity is missing, `unavailable` or `unknown` is **ignored**. When every signal of a room is
  ignored, or when the room has none, the room is never considered vacant (it keeps following its schedule).
- A **light left on keeps the room occupied**: only add lights and switches you really switch off when you
  leave.
- A signal counts as inactive **from the moment it stopped being active** (the power dropped under the
  threshold, the room sensor left the room), not from its last change: a standby power that keeps wobbling does
  not keep the room occupied. After a restart of HA Climate, the last change of the entity is used instead.
- With a **minimum presence** (room editor, *Delays and reactions*; 0 by default), a room vacant longer than its
  vacancy delay stays set back until a presence has lasted that long without interruption: walking through it
  changes nothing. While the vacancy delay is still running, any presence counts at once. A motion sensor must
  stay `on` longer than the minimum presence while somebody moves around, otherwise the room is never seen as
  occupied: keep the value below the hold time of the sensor.
- Rooms configured before this feature keep their presence sensor as one *Active* signal.

### Leaving a room during a boost

*Room left during a boost* (room editor, *Delays and reactions*) says what happens to a running boost once the room has
been vacant for its vacancy delay:

- **Keep the boost** (default): it goes on until its end, at the temperature you chose.
- **End the boost**: the room follows the *room vacancy* rule, and the boost does not come back with the next presence.
- **Ask with a notification**: a notification offers to keep the boost or to go back to the schedule. Without an answer
  the boost goes on. The question is asked once per departure, and not while the boost has no effect (open window...).

A boost started while the room was already empty, to warm it up before you come, is never concerned. The setting is about
the room: when everybody leaves the **house**, the *house empty* rule stops the boost (see
[How decisions are made](#how-decisions-are-made)). The buttons need the **Home Assistant mobile app** (Android or iOS)
among the enabled destinations of the *Notifications* page, with the *Room left during a boost* type enabled; an
answer given while HA Climate is stopped or disconnected is lost.

## Pause

The **HA Climate active** switch (on the Overview and in Settings) pauses HA Climate without losing anything.
While it is paused, **HA Climate controls nothing**, so you can use your heaters and air conditioners freely:

- no command is sent to any device, no `notify` notification and no persistent notification is created;
- no anti-cycling postponement and no "device not responding" watch: nothing is commanded;
- a change you make on a device is not turned into a manual override, and boosts are unavailable;
- the overview shows a banner with a **Resume** button, and each room card a **Simulation** chip with the target it
  *would* apply.

HA Climate keeps **observing and deciding** with the current season: rules, timers and alerts keep working (alerts
are displayed but not notified), and the **History** keeps recording every decision change as what HA Climate
*would* have done, clearly marked as not applied ("Paused: HA Climate would have turned the heating off. Nothing
was sent. Reason: nobody home since 07:30. Trigger: Alice left."). Pausing and resuming are themselves recorded,
with the Home Assistant user.

- **Pausing** dismisses the Home Assistant persistent notifications HA Climate created (the alerts stay visible in
  the interface). Boosts and manual overrides that were running keep their timers, but are ignored while paused.
- **Resuming** re-evaluates every room at once: commands are sent normally (anti-cycling applies), alerts opened
  while paused and never notified are notified (respecting the notification type settings) and their persistent
  notifications are recreated.

Versions before 0.2.0 had an "Off" season for this; an installation that was "Off" is now "Winter" and paused.

## Language and theme

The interface follows your Home Assistant profile: language (English or French) and light/dark theme are detected
from Home Assistant when the panel is embedded. Without it (for example opened directly), the browser language and
`prefers-color-scheme` are used. You can force a language and a theme in **Settings**; that choice is stored on
the server.

Notifications have no profile to follow: they use the *Language of notifications and history* of **Settings**, which
by default is the language of the Home Assistant server (*Settings > System > General*), not the one of your profile.
Each enabled destination of the *Notifications* page can have its own language instead.

## Backups

The add-on stores everything (rooms, schedules, history, secrets) in `/data`, which is included in Home Assistant
backups (`hot` backup: the add-on keeps running; the database is consistent, SQLite being used in WAL mode).
Restoring a Home Assistant backup restores the add-on's data. The **Settings** page also offers a JSON **export**
and **import** of your configuration, useful to move to another installation.
## Turning a room off for a while

When something else heats the room (a fireplace, a stove...), there are two ways to keep its devices off. Both beat a
boost, the schedule, pre-heating and the away preset.

- **From the overview**: press **Turn off** on the room card and choose a duration or a time (the next time the clock of
  Home Assistant shows it, so possibly tomorrow). The schedule resumes at that time, or when you press
  **Turn back on**. It replaces a running boost or manual change, and a new boost or a manual change on the
  device replaces it.
- **With stop signals** (room editor, up to 20): entities that keep the room off as long as one of them is active, for
  example a flue temperature *above* a threshold or a virtual switch. They work like the
  [presence signals](#presence-signals), with the same three kinds; a missing or unavailable signal is ignored. The card
  cannot override them: the room resumes when the signal stops.

## Troubleshooting

- **The panel is empty or shows "engine not connected"**: check the add-on **Log** tab. The engine reconnects to
  Home Assistant by itself and is restarted automatically if it stops.
- **A room is "not controlled" with an alert**: its temperature sensor or a device is `unavailable`; the room
  resumes by itself when the entity is back.
- **Somebody is in the room but it stays off**: the room card on the overview says why. Presence never starts a room by
  itself, it only avoids the setback of a vacant room: during a schedule slot whose preset is **Off** in that room, the
  room stays off whoever is there. Start a boost to choose a temperature for a while, or change the slot, or the
  preset's temperature in the room editor.
- **Nothing happens, and the overview shows a banner**: HA Climate is paused (see [Pause](#pause)); press **Resume**.
- **Need more detail**: set `log_level` to `debug` and restart; logs are JSON lines on the add-on Log tab.
- A Docker health check probes `/api/health`; turn on **Watchdog** on the add-on page to have it restarted automatically when it stops answering.

## Privacy

All data stays on your Home Assistant host. The add-on only communicates with Home Assistant (via the Supervisor
proxy), sends no telemetry and makes no external request. The web interface is reachable only through Home
Assistant's ingress.
