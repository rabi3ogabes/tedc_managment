import 'package:material_ui/material_ui.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:tedc_mobile/core/theme/app_theme.dart';
import 'package:tedc_mobile/core/theme/brand.dart';

void main() {
  test('brand colours and the occasion are read from the mobile config', () {
    final b = Brand.fromConfig({
      'data': {
        'brand': {'primary': '#0E4B6B', 'accent': '#D9B35F', 'background': 'nope'},
        'occasion': {'id': 'teachers_day', 'name_ar': 'يوم المعلم', 'name_en': "Teachers' Day"},
        'loading': {'message_ar': 'شكراً لمعلمينا', 'message_en': 'Thank you, teachers'},
      },
    }, arabic: false);
    expect(b.primary, const Color(0xFF0E4B6B));
    expect(b.background, isNull, reason: 'a bad value is ignored');
    expect(b.occasionName, "Teachers' Day");
    expect(b.message, 'Thank you, teachers');
  });

  test('without a config, or with a broken one, the default identity applies', () {
    expect(Brand.fromConfig(null, arabic: true).primary, isNull);
    expect(Brand.fromConfig({'data': 'x'}, arabic: true).occasionName, isNull);
    expect(AppTheme.light(const Locale('ar')).colorScheme.primary, AppColors.navy900);
  });

  test('the theme follows the chosen colours', () {
    AppColors.apply(primary: const Color(0xFF0E4B6B));
    addTearDown(AppColors.apply);
    expect(AppTheme.light(const Locale('en')).colorScheme.primary, const Color(0xFF0E4B6B));
  });

  test('the palette is derived from the chosen colour and restored to the default', () {
    final before = AppColors.signature;
    AppColors.apply(primary: const Color(0xFF0E4B6B), accent: const Color(0xFFD9B35F));
    expect(AppColors.navy900, const Color(0xFF0E4B6B));
    expect(AppColors.navy950.computeLuminance(), lessThan(AppColors.navy900.computeLuminance()));
    expect(AppColors.navy100.computeLuminance(), greaterThan(.8));
    expect(AppColors.signature, isNot(before));
    AppColors.apply();
    expect(AppColors.navy900, const Color(0xFF8A1538));
    expect(AppColors.signature, before);
  });

  test('the loading style and the fonts come from the config; unknown styles fall back', () {
    final b = Brand.fromConfig({
      'data': {
        'loading': {'style': 'crescent', 'background': '#161738', 'accent': '#D9B35F'},
        'typography': {'arabic_family': 'Cairo', 'latin_family': 'Inter', 'arabic_font_url': null},
      },
    }, arabic: true);
    expect(b.loadingStyle, 'crescent');
    expect(b.loadingBackground, const Color(0xFF161738));
    expect(b.arabicFont, 'Cairo');
    expect(Brand.fromConfig({'data': {'loading': {'style': 'weird'}}}, arabic: true).loadingStyle, 'emblem');
  });

  test('the home-screen cards follow the dashboard: their order, the hidden ones left out, unknown names ignored', () {
    Brand of(Object? sections) => Brand.fromConfig({'data': {'home': {'sections': sections}}}, arabic: true);
    expect(of(['programs', 'hours', 'bogus', 'todo']).homeSections, ['programs', 'hours', 'todo']);
    expect(of(<String>[]).homeSections, isEmpty);
    expect(of(null).homeSections, Brand.defaultHomeSections);
    // With nothing chosen, the session of now leads the trainee's home and the quick ways follow it.
    expect(Brand.none.homeSections.take(3), ['scan', 'shortcuts', 'programs']);
    expect(of(['shortcuts', 'scan']).homeSections, ['shortcuts', 'scan']);
  });
}
