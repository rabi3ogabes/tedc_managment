import 'package:material_ui/material_ui.dart';
import 'package:go_router/go_router.dart';

import '../../core/format.dart';
import '../../core/l10n/strings.dart';
import '../../core/models.dart';
import '../../core/theme/app_style.dart';
import '../../core/theme/app_theme.dart';
import '../../core/widgets/brand.dart';
import '../../core/widgets/widgets.dart';
import '../wayfinding/classroom_sheet.dart';
import '../workspace/parts.dart';
import '../workspace/workspace.dart';

/// The trainee's home, in the same hand as the supervisor's and the trainer's: the session of now (or the next one) with
/// what to do about it, the quick ways, and the programmes they are registered in as slides, each with its days to come.
/// What the cards decide is kept in [TraineeHome] so it can be tested by itself.
abstract final class TraineeHome {
  /// The session the home leads with: the one happening now (or about to start), else the next one. Each is a row of
  /// `/me/home` (`current_session`, `next_session`).
  static Json? lead(Json? current, Json? next) => current ?? next;

  /// Where a session stands for the trainee: `live` (it has started), `soon` (the check-in is open before it starts),
  /// `next` (a later session: there is nothing to scan yet).
  static String state(Json session, {required bool current}) => !current ? 'next' : (session.flag('live') ? 'live' : 'soon');

  /// The days of a programme still to come, as the slide shows them: the first [most], and how many more there are.
  static (List<Json> shown, int more) days(Json row, {int most = 3}) {
    final all = row.list('days');
    // The server lists the first few days still to come and counts them all.
    final left = row.number('days_total').toInt() - row.number('days_done').toInt();
    final shown = all.take(most).toList();
    return (shown, (left > all.length ? left : all.length) - shown.length);
  }

  /// A programme of one day has nothing to list under it: its day is its date.
  static bool manyDays(Json row) => row.number('days_total') > 1;

  /// Which day of the programme comes next, out of how many: «اليوم 3 من 5». Null before the days are known.
  static (int next, int total)? progress(Json row) {
    final total = row.number('days_total').toInt();
    final done = row.number('days_done').toInt();
    return total <= 0 ? null : ((done + 1).clamp(1, total), total);
  }

  /// The rows of «الجلسات القادمة» without the session the home already leads with.
  static List<Json> rest(List<Json> upcoming, Json? lead) => lead == null ? upcoming : [for (final u in upcoming) if (u.str('id') != lead.str('id')) u];
}

/// The session of now, or the next one: what it is, when and where, the way to its room and to the place on the map, and
/// — while the check-in is open — «سجّل حضوري» with the trainee's own code beside it.
class TraineeNowCard extends StatelessWidget {
  const TraineeNowCard({super.key, required this.session, required this.current});

  final Json session;

  /// Whether this is the session happening now or about to start (the check-in is open), not just the next one.
  final bool current;

  @override
  Widget build(BuildContext context) {
    final s = context.s;
    final fmt = Fmt(s.languageCode);
    final state = TraineeHome.state(session, current: current);
    final live = state == 'live';
    final starts = session.date('starts_at');
    final ends = session.date('ends_at');
    final online = session.str('mode') == 'online';
    final hours = Workspace.sessionHours(session);
    final id = session.str('id');
    final under = [if (session.str('title').isNotEmpty) session.str('title'), if (session.str('location').isNotEmpty) session.str('location'), if (hours > 0) hoursLabel(s, hours)].join(' · ');
    final where = ClassroomTarget(roomId: session.str('room_id'), placeId: session.str('map_place'), program: session.str('program'), title: session.str('title'), startsAt: starts, endsAt: ends);
    final quiet = OutlinedButton.styleFrom(foregroundColor: Colors.white, side: BorderSide(color: Colors.white.withValues(alpha: .45)), padding: const EdgeInsets.symmetric(vertical: 12, horizontal: 10));

    return Container(
      decoration: BoxDecoration(
        gradient: LinearGradient(begin: Alignment.topRight, end: Alignment.bottomLeft, colors: [AppColors.navy950, AppColors.navy900, AppColors.navy700]),
        borderRadius: BorderRadius.circular(AppStyle.radius(6)),
        boxShadow: [BoxShadow(color: AppColors.navy900.withValues(alpha: .28), blurRadius: 24, offset: const Offset(0, 12))],
      ),
      clipBehavior: Clip.antiAlias,
      child: Stack(children: [
        const Positioned.fill(child: DotPattern(opacity: .08)),
        Padding(
          padding: const EdgeInsets.all(18),
          child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 5),
                decoration: BoxDecoration(color: live ? AppColors.gold500 : Colors.white.withValues(alpha: .14), borderRadius: BorderRadius.circular(99)),
                child: Row(mainAxisSize: MainAxisSize.min, children: [
                  Icon(live ? Icons.sensors : Icons.schedule, size: 14, color: live ? AppColors.navy950 : AppColors.gold300),
                  const SizedBox(width: 5),
                  Text(s.t('trainee.now.$state'), style: TextStyle(color: live ? AppColors.navy950 : Colors.white, fontSize: 11.5, fontWeight: FontWeight.w800)),
                ]),
              ),
              const Spacer(),
              Flexible(
                flex: 3,
                child: Text(
                  current ? '${fmt.time(starts)} – ${fmt.time(ends)}' : '${fmt.weekdayShort(starts)} · ${fmt.time(starts)}',
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  textAlign: TextAlign.end,
                  style: TextStyle(color: AppColors.gold300, fontWeight: FontWeight.w800, fontSize: 13),
                ),
              ),
            ]),
            const SizedBox(height: 14),
            InkWell(
              key: ValueKey('now-open-$id'),
              onTap: id.isEmpty ? null : () => context.push('/sessions/$id'),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(session.str('program'), maxLines: 2, overflow: TextOverflow.ellipsis, style: const TextStyle(color: Colors.white, fontSize: 20, fontWeight: FontWeight.w800, height: 1.3)),
                if (under.isNotEmpty)
                  Padding(
                    padding: const EdgeInsets.only(top: 4),
                    child: Row(children: [
                      Icon(online ? Icons.laptop_chromebook : Icons.place_outlined, size: 15, color: Colors.white70),
                      const SizedBox(width: 5),
                      Expanded(child: Text(under, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(color: Colors.white70, fontSize: 13))),
                    ]),
                  ),
              ]),
            ),
            if (!online)
              Padding(
                padding: const EdgeInsets.only(top: 12),
                child: Wrap(spacing: 8, runSpacing: 8, children: [
                  SessionWay(sessionId: id, where: where, mode: session.str('mode'), onDark: true),
                  MapsLinks(roomId: session.str('room_id'), placeId: session.str('map_place'), mode: session.str('mode'), onDark: true),
                ]),
              ),
            const SizedBox(height: 16),
            if (current && !online) ...[
              SizedBox(
                width: double.infinity,
                child: FilledButton(
                  key: const ValueKey('now-scan'),
                  style: FilledButton.styleFrom(backgroundColor: AppColors.gold500, foregroundColor: AppColors.navy950, padding: const EdgeInsets.symmetric(vertical: 13)),
                  onPressed: () => context.push(session.flag('biometric_required') ? '/scan?biometric=1' : '/scan'),
                  child: Row(mainAxisAlignment: MainAxisAlignment.center, children: [
                    const Icon(Icons.qr_code_scanner, size: 20),
                    const SizedBox(width: 8),
                    Flexible(child: Text(s.t('trainee.checkIn'), maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 14.5))),
                  ]),
                ),
              ),
              const SizedBox(height: 8),
            ],
            Row(children: [
              Expanded(
                child: OutlinedButton(
                  key: const ValueKey('now-details'),
                  style: quiet,
                  onPressed: id.isEmpty ? null : () => context.push('/sessions/$id'),
                  child: _Label(Icons.event_note_outlined, s.t('trainee.sessionDetails')),
                ),
              ),
              const SizedBox(width: 8),
              Expanded(
                child: OutlinedButton(
                  key: const ValueKey('now-my-code'),
                  style: quiet,
                  onPressed: () => context.push('/my-qr'),
                  child: _Label(Icons.qr_code_2, s.t('myqr.title')),
                ),
              ),
            ]),
          ]),
        ),
      ]),
    );
  }
}

class _Label extends StatelessWidget {
  const _Label(this.icon, this.text);

  final IconData icon;
  final String text;

  @override
  Widget build(BuildContext context) => Row(mainAxisAlignment: MainAxisAlignment.center, children: [
        Icon(icon, size: 18),
        const SizedBox(width: 6),
        Flexible(child: Text(text, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontWeight: FontWeight.w800, fontSize: 13))),
      ]);
}

/// The trainee's quick ways: their attendance code, their training, their certificates, and the guide of the centre.
class TraineeShortcuts extends StatelessWidget {
  const TraineeShortcuts({super.key});

  @override
  Widget build(BuildContext context) {
    final s = context.s;
    return Row(children: [
      _Shortcut(key: const ValueKey('shortcut-code'), icon: Icons.qr_code_2, label: s.t('trainee.short.code'), onTap: () => context.push('/my-qr')),
      const SizedBox(width: 8),
      _Shortcut(key: const ValueKey('shortcut-training'), icon: Icons.school_outlined, label: s.t('nav.training'), onTap: () => context.go('/training')),
      const SizedBox(width: 8),
      _Shortcut(key: const ValueKey('shortcut-certificates'), icon: Icons.workspace_premium_outlined, label: s.t('nav.certificates'), onTap: () => context.go('/certificates')),
      const SizedBox(width: 8),
      _Shortcut(key: const ValueKey('shortcut-map'), icon: Icons.map_outlined, label: s.t('trainee.short.map'), onTap: () => context.push('/map')),
    ]);
  }
}

class _Shortcut extends StatelessWidget {
  const _Shortcut({super.key, required this.icon, required this.label, required this.onTap});

  final IconData icon;
  final String label;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) => Expanded(
        child: Semantics(
          button: true,
          label: label,
          excludeSemantics: true,
          child: Material(
            color: Colors.white,
            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(AppStyle.radius(-2)), side: BorderSide(color: AppColors.navy100)),
            clipBehavior: Clip.antiAlias,
            child: InkWell(
              onTap: onTap,
              child: Padding(
                padding: const EdgeInsets.symmetric(vertical: 12, horizontal: 4),
                child: Column(children: [
                  Container(
                    width: 38,
                    height: 38,
                    decoration: BoxDecoration(color: AppColors.gold100, borderRadius: BorderRadius.circular(12)),
                    child: Icon(icon, size: 20, color: AppColors.gold700),
                  ),
                  const SizedBox(height: 7),
                  Text(label, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(fontSize: 11.5, fontWeight: FontWeight.w800, color: AppColors.navy900)),
                ]),
              ),
            ),
          ),
        ),
      );
}

/// «برامجي القادمة» as slides: one programme to a slide, swiped sideways, with the dots of where one is. A slide names the
/// programme, how it is delivered, who trains it and how long it is, and lists its days still to come when it has more
/// than one. Nothing to show takes no space.
class ProgrammeSlider extends StatefulWidget {
  const ProgrammeSlider({super.key, required this.items});

  /// Rows of `/me/home` → `upcoming_programs`.
  final List<Json> items;

  @override
  State<ProgrammeSlider> createState() => _ProgrammeSliderState();
}

class _ProgrammeSliderState extends State<ProgrammeSlider> {
  final _pages = PageController(viewportFraction: .92);
  int _page = 0;

  @override
  void dispose() {
    _pages.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final items = widget.items;
    if (items.isEmpty) return const SizedBox.shrink();
    final s = context.s;
    final page = _page.clamp(0, items.length - 1);
    // Every slide is as tall as the tallest needs: the ones with days listed under them.
    final tall = items.any(TraineeHome.manyDays);
    return Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
      SectionTitle(s.t('home.myPrograms'), action: TextButton(onPressed: () => context.go('/training'), child: Text(s.t('common.viewAll')))),
      SizedBox(
        height: tall ? 318 : 214,
        child: PageView.builder(
          key: const ValueKey('programme-slides'),
          controller: _pages,
          padEnds: false,
          clipBehavior: Clip.none,
          itemCount: items.length,
          onPageChanged: (i) => setState(() => _page = i),
          itemBuilder: (_, i) => Padding(padding: const EdgeInsetsDirectional.only(end: 10), child: ProgrammeSlide(row: items[i])),
        ),
      ),
      if (items.length > 1)
        Padding(
          padding: const EdgeInsets.only(top: 12),
          child: Row(mainAxisAlignment: MainAxisAlignment.center, children: [
            for (var i = 0; i < items.length; i++)
              AnimatedContainer(
                duration: const Duration(milliseconds: 220),
                curve: Curves.easeOutCubic,
                margin: const EdgeInsets.symmetric(horizontal: 3),
                width: i == page ? 22 : 7,
                height: 7,
                decoration: BoxDecoration(color: i == page ? AppColors.navy900 : AppColors.navy100, borderRadius: BorderRadius.circular(99)),
              ),
          ]),
        ),
    ]);
  }
}

IconData _modeIcon(String mode) => switch (mode) { 'online' => Icons.laptop_chromebook, 'hybrid' => Icons.devices, _ => Icons.school };

/// One programme the trainee is registered in: what it is, and its days still to come.
class ProgrammeSlide extends StatelessWidget {
  const ProgrammeSlide({super.key, required this.row});

  final Json row;

  @override
  Widget build(BuildContext context) {
    final s = context.s;
    final fmt = Fmt(s.languageCode);
    final program = row.obj('program') ?? const {};
    final mode = row.str('mode', 'in_person');
    final id = row.str('registration_id');
    final next = row.date('next_session_at');
    final start = program.date('start_date');
    final hours = row.number('hours');
    final trainers = (row['trainers'] as List? ?? const []).map((e) => e.toString()).where((e) => e.isNotEmpty).toList();
    final progress = TraineeHome.progress(row);
    final many = TraineeHome.manyDays(row);
    final (days, more) = TraineeHome.days(row);
    final facts = [
      if (progress != null && many) s.t('trainee.dayOf').replaceFirst('{n}', fmt.number(progress.$1)).replaceFirst('{t}', fmt.number(progress.$2)),
      if (hours > 0) hoursLabel(s, hours),
      if (row.number('days_done') > 0) s.t('trainee.attended').replaceFirst('{a}', fmt.number(row.number('attended'))).replaceFirst('{d}', fmt.number(row.number('days_done'))),
    ].join(' · ');
    Widget pill(String text, {bool gold = false, IconData? icon}) => Container(
          padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
          decoration: BoxDecoration(color: gold ? AppColors.gold500 : Colors.white.withValues(alpha: .16), borderRadius: BorderRadius.circular(99)),
          child: Row(mainAxisSize: MainAxisSize.min, children: [
            if (icon != null) ...[Icon(icon, size: 13, color: gold ? AppColors.navy950 : Colors.white), const SizedBox(width: 5)],
            Flexible(child: Text(text, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(color: gold ? AppColors.navy950 : Colors.white, fontSize: 11, fontWeight: FontWeight.w800))),
          ]),
        );

    return Semantics(
      button: true,
      label: program.str('title'),
      child: Material(
        color: Colors.transparent,
        borderRadius: BorderRadius.circular(AppStyle.radius(6)),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          key: ValueKey('slide-$id'),
          onTap: id.isEmpty ? null : () => context.push('/registrations/$id'),
          child: Ink(
            decoration: BoxDecoration(
              gradient: LinearGradient(begin: Alignment.topRight, end: Alignment.bottomLeft, colors: [AppColors.navy900, AppColors.navy700]),
              borderRadius: BorderRadius.circular(AppStyle.radius(6)),
            ),
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Row(children: [
                  Flexible(child: pill(s.t('mode.$mode'), gold: true, icon: _modeIcon(mode))),
                  const SizedBox(width: 6),
                  Flexible(child: pill(s.status(row.str('registration_status')))),
                ]),
                const SizedBox(height: 10),
                Text(program.str('title'), maxLines: 2, overflow: TextOverflow.ellipsis, style: const TextStyle(color: Colors.white, fontSize: 18, fontWeight: FontWeight.w800, height: 1.25)),
                if (trainers.isNotEmpty)
                  Padding(
                    padding: const EdgeInsets.only(top: 5),
                    child: Row(children: [
                      Icon(Icons.co_present_outlined, size: 14, color: AppColors.gold300),
                      const SizedBox(width: 6),
                      Expanded(child: Text(trainers.join('، '), key: ValueKey('slide-trainers-$id'), maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(color: Colors.white70, fontSize: 12.5))),
                    ]),
                  ),
                if (facts.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 4), child: Text(facts, maxLines: 1, overflow: TextOverflow.ellipsis, style: TextStyle(color: AppColors.gold300, fontSize: 12, fontWeight: FontWeight.w700))),
                const SizedBox(height: 10),
                if (many && days.isNotEmpty) ...[
                  // The days still to come: the next one stands out.
                  for (final (i, day) in days.indexed)
                    Container(
                      key: ValueKey('slide-day-${day.str('id')}'),
                      margin: const EdgeInsets.only(bottom: 6),
                      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                      decoration: BoxDecoration(color: Colors.white.withValues(alpha: i == 0 ? .2 : .09), borderRadius: BorderRadius.circular(12), border: i == 0 ? Border.all(color: AppColors.gold300.withValues(alpha: .7)) : null),
                      child: Row(children: [
                        Icon(i == 0 ? Icons.play_arrow_rounded : Icons.event_outlined, size: 15, color: AppColors.gold300),
                        const SizedBox(width: 6),
                        // The day and its hour are read whole; the room takes what is left of the line.
                        Text('${fmt.weekdayShort(day.date('starts_at'))} · ${fmt.time(day.date('starts_at'))}', maxLines: 1, style: const TextStyle(color: Colors.white, fontSize: 12.5, fontWeight: FontWeight.w700)),
                        const SizedBox(width: 8),
                        Expanded(child: Text(day.str('location'), maxLines: 1, overflow: TextOverflow.ellipsis, textAlign: TextAlign.end, style: const TextStyle(color: Colors.white70, fontSize: 11.5))),
                      ]),
                    ),
                  if (more > 0) Text(s.count('trainee.moreDays', more), style: const TextStyle(color: Colors.white70, fontSize: 11.5, fontWeight: FontWeight.w700)),
                ] else
                  Row(children: [
                    Icon(Icons.event_outlined, size: 15, color: AppColors.gold300),
                    const SizedBox(width: 6),
                    Expanded(child: Text(next != null ? '${fmt.weekdayShort(next)} · ${fmt.time(next)}' : (start != null ? fmt.date(start) : s.t('trainee.noDate')), maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(color: Colors.white, fontSize: 12.5, fontWeight: FontWeight.w700))),
                  ]),
                const Spacer(),
                Container(
                  height: 38,
                  padding: const EdgeInsets.symmetric(horizontal: 16),
                  decoration: BoxDecoration(gradient: AppColors.goldGradient, borderRadius: BorderRadius.circular(99)),
                  child: Row(mainAxisSize: MainAxisSize.min, children: [
                    Icon(Icons.play_circle_outline, size: 18, color: AppColors.navy950),
                    const SizedBox(width: 8),
                    Text(s.t('home.openProgram'), style: TextStyle(color: AppColors.navy950, fontWeight: FontWeight.w800, fontSize: 13)),
                  ]),
                ),
              ]),
            ),
          ),
        ),
      ),
    );
  }
}
